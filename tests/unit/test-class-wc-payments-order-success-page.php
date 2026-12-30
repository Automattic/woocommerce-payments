<?php
/**
 * Class WC_Payments_Order_Success_Page_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\EmailEditor\Engine\Logger\Email_Editor_Logger;
use Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags\Personalization_Tags_Registry;
use Automattic\WooCommerce\Internal\EmailEditor\PersonalizationTags\OrderTagsProvider;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Order_Status;

/**
 * WC_Payments_Order_Success_Page unit tests.
 */
class WC_Payments_Order_Success_Page_Test extends WCPAY_UnitTestCase {
	const BANK_FUNDED_LINK_DETAILS = [
		'type' => 'link',
		'link' => [ 'funding_source_group' => 'lfsg_003' ],
	];

	/**
	 * WC_Payments_Order_Success_Page Instance.
	 *
	 * @var WC_Payments_Order_Success_Page
	 */
	private $payments_order_success_page;

	/**
	 * The gateway replaced by set_account_country(), restored in tear_down().
	 *
	 * @var WC_Payment_Gateway_WCPay|null
	 */
	private $original_gateway = null;

	public function set_up() {
		parent::set_up();

		$this->payments_order_success_page = new WC_Payments_Order_Success_Page();
		$this->payments_order_success_page->init_hooks();
	}

	public function tear_down() {
		if ( null !== $this->original_gateway ) {
			WC_Payments::set_gateway( $this->original_gateway );
			$this->original_gateway = null;
		}
		global $wp;
		unset( $_GET['key'] );
		unset( $wp->query_vars['order-received'] );
		if ( WC()->session ) {
			WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY, null );
			WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY, null );
		}
		parent::tear_down();
	}

	/**
	 * Replaces the main gateway with one reporting the given account country.
	 *
	 * @param string $account_country The account country to report.
	 */
	private function set_account_country( $account_country ) {
		$this->original_gateway = WC_Payments::get_gateway();
		$gateway                = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_account_country' )->willReturn( $account_country );
		WC_Payments::set_gateway( $gateway );
	}

	/**
	 * Builds a WooPayments order with the given intent attached.
	 *
	 * @param string $intent_id The payment intent id to attach to the order.
	 * @return WC_Order
	 */
	private function create_paid_woopayments_order( $intent_id = 'pi_abc123' ) {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->set_total( '50' );
		$order->set_date_paid( time() );
		$order->save();

		return $order;
	}

	/**
	 * Records the intent the current session paid, mirroring what the gateway stores at payment time.
	 *
	 * @param string $intent_id The paid intent id.
	 */
	private function set_session_paid_intent_id( $intent_id ) {
		WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY, $intent_id );
		WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY, (string) WC()->session->get_customer_id() );
	}

	public function test_skips_email_verification_for_the_session_that_paid() {
		$order = $this->create_paid_woopayments_order( 'pi_abc123' );
		$this->set_session_paid_intent_id( 'pi_abc123' );

		$this->assertFalse(
			$this->payments_order_success_page->maybe_skip_email_verification_after_payment( true, $order, 'order-received' )
		);
	}

	public function test_keeps_email_verification_when_the_session_has_no_paid_intent() {
		// A bare order-key leak in another session carries no paid intent, so verification still applies.
		$order = $this->create_paid_woopayments_order( 'pi_abc123' );

		$this->assertTrue(
			$this->payments_order_success_page->maybe_skip_email_verification_after_payment( true, $order, 'order-received' )
		);
	}

	public function test_keeps_email_verification_when_the_session_intent_does_not_match_the_order() {
		$order = $this->create_paid_woopayments_order( 'pi_abc123' );
		$this->set_session_paid_intent_id( 'pi_someone_elses' );

		$this->assertTrue(
			$this->payments_order_success_page->maybe_skip_email_verification_after_payment( true, $order, 'order-received' )
		);
	}

	public function test_keeps_email_verification_when_the_paid_intent_was_stored_in_another_session() {
		$order = $this->create_paid_woopayments_order( 'pi_abc123' );
		$this->set_session_paid_intent_id( 'pi_abc123' );
		WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY, 't_another_session' );

		$this->assertTrue(
			$this->payments_order_success_page->maybe_skip_email_verification_after_payment( true, $order, 'order-received' )
		);
	}

	public function test_keeps_email_verification_outside_the_order_received_context() {
		$order = $this->create_paid_woopayments_order( 'pi_abc123' );
		$this->set_session_paid_intent_id( 'pi_abc123' );

		$this->assertTrue(
			$this->payments_order_success_page->maybe_skip_email_verification_after_payment( true, $order, 'order-pay' )
		);
	}

	public function test_enqueue_scripts_loads_the_receipt_script_without_the_translation_scripts() {
		// Without this hook nothing calls enqueue_scripts() on the front end.
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', [ $this->payments_order_success_page, 'enqueue_scripts' ] ) );

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		try {
			$this->payments_order_success_page->enqueue_scripts();

			$this->assertTrue( wp_script_is( 'WCPAY_SUCCESS_PAGE', 'enqueued' ) );
			// Holds while client/success has no translatable strings. Once it imports
			// @wordpress/i18n, a local build's dist/success.asset.php declares wp-i18n,
			// the shared registration sets translations, and this line should go.
			$this->assertNotContains( 'wp-i18n', wp_scripts()->registered['WCPAY_SUCCESS_PAGE']->deps );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
			wp_dequeue_script( 'WCPAY_SUCCESS_PAGE' );
			wp_deregister_script( 'WCPAY_SUCCESS_PAGE' );
			wp_dequeue_style( 'wcpay-success-css' );
			wp_deregister_style( 'wcpay-success-css' );
		}
	}

	public function test_show_card_payment_method_name_without_card_brand() {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments' );

		$payment_method = $this->getMockBuilder( '\WCPay\Payment_Methods\UPE_Payment_Method' )
			->disableOriginalConstructor()
			->getMock();
		$payment_method->method( 'get_title' )->willReturn( 'Credit Card' );

		$result = $this->payments_order_success_page->show_card_payment_method_name( $order, $payment_method );

		$this->assertEquals( 'Credit Card', $result );
	}

	public function test_show_card_payment_method_name_with_brand_and_last4() {
		$order = new WC_Order();
		$order->add_meta_data( '_card_brand', 'visa' );
		$order->add_meta_data( 'last4', '4242' );
		$order->set_payment_method( 'woocommerce_payments' );

		$payment_method = $this->getMockBuilder( '\WCPay\Payment_Methods\UPE_Payment_Method' )
			->disableOriginalConstructor()
			->getMock();
		$payment_method->method( 'get_title' )->willReturn( 'Credit Card' );

		$result = $this->payments_order_success_page->show_card_payment_method_name( $order, $payment_method );

		$this->assertStringContainsString( 'wc-payment-gateway-method-logo-wrapper wc-payment-card-logo', $result );
		$this->assertStringContainsString( 'img alt="Credit Card"', $result );
		$this->assertStringContainsString( 'visa.svg', $result );
		$this->assertStringContainsString( '4242', $result );
	}

	public function test_show_card_payment_method_name_with_brand_only() {
		$order = new WC_Order();
		$order->add_meta_data( '_card_brand', 'mastercard' );
		$order->set_payment_method( 'woocommerce_payments' );

		$payment_method = $this->getMockBuilder( '\WCPay\Payment_Methods\UPE_Payment_Method' )
			->disableOriginalConstructor()
			->getMock();
		$payment_method->method( 'get_title' )->willReturn( 'Credit Card' );

		$result = $this->payments_order_success_page->show_card_payment_method_name( $order, $payment_method );

		$this->assertStringContainsString( 'wc-payment-gateway-method-logo-wrapper wc-payment-card-logo', $result );
		$this->assertStringContainsString( 'img alt="Credit Card"', $result );
		$this->assertStringContainsString( 'mastercard.svg', $result );
		$this->assertStringNotContainsString( '•••', $result );
	}

	public function test_card_payment_title_changes_only_on_the_order_received_page() {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_payment_method_title( 'Card at checkout' );
		$order->update_meta_data( '_card_brand', 'visa' );
		$order->update_meta_data( 'last4', '4242' );
		$order->save();

		$on_receipt_page = false;
		$is_receipt_page = static function () use ( &$on_receipt_page ) {
			return $on_receipt_page;
		};
		add_filter( 'woocommerce_is_order_received_page', $is_receipt_page, PHP_INT_MAX );
		$this->payments_order_success_page->register_payment_method_override();

		try {
			$this->assertSame( 'Card at checkout', $order->get_payment_method_title() );

			$on_receipt_page = true;
			$title           = $order->get_payment_method_title();

			$this->assertStringContainsString( 'wc-payment-card-logo', $title );
			$this->assertStringContainsString( 'assets/images/cards/visa.svg', $title );
			$this->assertStringContainsString( '••• 4242', $title );
		} finally {
			$this->payments_order_success_page->unregister_payment_method_override();
			remove_filter( 'woocommerce_is_order_received_page', $is_receipt_page, PHP_INT_MAX );
		}
	}

	public function test_show_woocommerce_payments_payment_method_name_shows_link_for_one_off_link_payment() {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->save();
		WC_Payments::get_order_service()->store_payment_method_details( $order, [ 'type' => Payment_Method::LINK ] );

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			$result = $this->payments_order_success_page->show_woocommerce_payments_payment_method_name( 'Card', $order );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertStringContainsString( 'alt="Link"', $result );
	}

	public function test_show_woocommerce_payments_payment_method_name_shows_link_funding_source() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'woocommerce_payments' );
		WC_Payments::get_order_service()->store_payment_method_details( $order, self::BANK_FUNDED_LINK_DETAILS );
		$order->save();

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			$result = $this->payments_order_success_page->show_woocommerce_payments_payment_method_name( 'Card', $order );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertStringContainsString( 'alt="Link"', $result );
		$this->assertStringContainsString( 'Bank', $result );
	}

	public function test_order_totals_show_link_funding_source() {
		$this->set_account_country( Country_Code::UNITED_STATES );
		$order = $this->create_link_order( self::BANK_FUNDED_LINK_DETAILS );

		$totals = $order->get_order_item_totals();

		$this->assertSame( 'Link (bank)', $totals['payment_method']['value'] );
	}

	public function test_link_wallet_funding_on_order_confirmation() {
		$order = $this->create_link_order(
			[
				'type' => Payment_Method::CARD,
				'card' => [
					'wallet' => [
						'type' => Payment_Method::LINK,
						'link' => [ 'funding_source_group' => 'lfsg_003' ],
					],
				],
			]
		);
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', Payment_Method::LINK );
		$order->update_meta_data( 'last4', '4242' );
		$order->save();

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		$this->payments_order_success_page->register_payment_method_override();
		try {
			$title = $order->get_payment_method_title();
			add_filter( 'wc_payments_thank_you_page_lpm_payment_method_logo_url', '__return_empty_string' );
			$without_logo = $order->get_payment_method_title();
		} finally {
			remove_filter( 'wc_payments_thank_you_page_lpm_payment_method_logo_url', '__return_empty_string' );
			$this->payments_order_success_page->unregister_payment_method_override();
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertStringContainsString( 'alt="Link"', $title );
		$this->assertSame( 'Bank ••• 4242', trim( wp_strip_all_tags( $title ) ) );
		$this->assertSame( 'Link (bank) ••• 4242', $without_logo );
	}

	/**
	 * @dataProvider provider_express_link_without_funding_source
	 */
	public function test_express_link_without_funding_source_keeps_express_title( ?array $payment_method_details ) {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_payment_method_title( 'Link' );
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', Payment_Method::LINK );
		$order->update_meta_data( 'last4', '4242' );
		$order->save();
		if ( null !== $payment_method_details ) {
			WC_Payments::get_order_service()->store_payment_method_details( $order, $payment_method_details );
		}

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			$title = $this->payments_order_success_page->show_woocommerce_payments_payment_method_name( 'Link', $order );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertStringContainsString( 'alt="Link"', $title );
		$this->assertSame( '••• 4242', trim( wp_strip_all_tags( $title ) ) );
	}

	public function provider_express_link_without_funding_source(): array {
		return [
			'unknown funding source group' => [
				[
					'type' => Payment_Method::LINK,
					'link' => [ 'funding_source_group' => 'lfsg_004' ],
				],
			],
			'no payment method details'    => [ null ],
		];
	}

	public function test_link_funding_filters_accept_one_argument() {
		$rows    = [
			'payment_method' => [
				'label' => 'Payment method:',
				'value' => 'Link',
			],
		];
		$receipt = [ 'payment_method' => 'Link' ];
		$args    = [ 'render_callback' => '__return_empty_string' ];

		$this->assertSame( $rows, $this->payments_order_success_page->show_link_funding_source_in_order_totals( $rows ) );
		$this->assertSame( $receipt, $this->payments_order_success_page->show_link_funding_source_on_receipt( $receipt ) );
		$this->assertSame( $args, $this->payments_order_success_page->filter_order_confirmation_summary_args( $args ) );
	}

	public function test_confirmation_summary_shows_funding_without_the_status_block() {
		global $wp;
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'woocommerce/order-confirmation-summary' ) ) {
			$this->markTestSkipped( 'WooCommerce does not register the order confirmation summary block.' );
		}
		$order = $this->create_link_order( self::BANK_FUNDED_LINK_DETAILS );
		$order->set_customer_id( 0 );
		$order->save();
		$previous_id                      = get_query_var( 'order-received' );
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order->get_order_key();
		set_query_var( 'order-received', $order->get_id() );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			$html = do_blocks( '<!-- wp:woocommerce/order-confirmation-summary /-->' );
			$raw  = $order->get_payment_method_title();
		} finally {
			set_query_var( 'order-received', $previous_id );
			unset( $_GET['key'] );
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertStringContainsString( 'alt="Link"', $html );
		$this->assertStringContainsString( 'Bank', wp_strip_all_tags( $html ) );
		$this->assertSame( 'Link', $raw );
	}

	public function test_link_funding_keeps_a_custom_payment_logo_renderer() {
		$page  = new class() extends WC_Payments_Order_Success_Page {
			public function show_lpm_payment_method_name( $gateway, $payment_method ) {
				return 'Custom ' . $payment_method->get_title( $gateway->get_account_country() );
			}
		};
		$order = $this->create_link_order( self::BANK_FUNDED_LINK_DETAILS );

		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		try {
			$title = $page->show_woocommerce_payments_payment_method_name( 'Link', $order );
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		}

		$this->assertSame( 'Custom Link Bank', $title );
	}

	public function test_totals_and_printable_receipt_keep_original_brand_and_digits() {
		$this->set_account_country( Country_Code::UNITED_STATES );
		$order = $this->create_link_order(
			[
				'type' => Payment_Method::CARD,
				'card' => [
					'last4'  => '4242',
					'wallet' => [
						'type' => Payment_Method::LINK,
						'link' => [ 'funding_source_group' => 'lfsg_000' ],
					],
				],
			]
		);
		$order->set_payment_method_title( 'Onelink' );
		$order->save();

		/** This filter is documented in woocommerce/includes/abstracts/abstract-wc-order.php. */
		$rows = apply_filters( 'woocommerce_get_order_item_totals', [ 'payment_method' => [ 'value' => 'Onelink - 4242' ] ], $order, 'excl' );
		/** This filter is documented in woocommerce/src/Internal/ReceiptRendering/ReceiptRenderingEngine.php. */
		$data = apply_filters(
			'woocommerce_printable_order_receipt_data',
			[
				'payment_method'            => 'Onelink',
				'payment_info'              => [ 'card_last4' => '4242' ],
				'show_payment_method_title' => false,
			],
			$order
		);

		$this->assertSame( 'Onelink (card) - 4242', $rows['payment_method']['value'] );
		$this->assertSame( 'Onelink (card) - 4242', $data['payment_method'] );
		$this->assertTrue( $data['show_payment_method_title'] );
		$this->assertSame( 'Onelink', $order->get_payment_method_title() );
	}

	public function test_block_email_payment_method_tag_shows_funding_only_for_link_orders() {
		if ( ! class_exists( OrderTagsProvider::class ) || ! method_exists( Personalization_Tags_Registry::class, 'unregister' ) ) {
			$this->markTestSkipped( 'This WooCommerce version cannot replace an email personalization tag.' );
		}

		$registry = new Personalization_Tags_Registry( new Email_Editor_Logger() );
		( new OrderTagsProvider() )->register_tags( $registry );
		/** This filter is documented in the email editor's class-personalization-tags-registry.php. */
		apply_filters( 'woocommerce_email_editor_register_personalization_tags', $registry );
		$tag   = $registry->get_by_token( '[woocommerce/order-payment-method]' );
		$order = $this->create_link_order( self::BANK_FUNDED_LINK_DETAILS );

		$this->assertSame( 'Link (bank)', $tag->execute_callback( [ 'order' => $order ] ) );
		$this->assertSame( 'Link', $order->get_payment_method_title() );

		$order->set_payment_method( 'cod' );
		$order->set_payment_method_title( 'Cash' );

		$this->assertSame( 'Cash', $tag->execute_callback( [ 'order' => $order ] ) );
		$this->assertSame( '', $tag->execute_callback( [] ) );
	}

	/**
	 * @dataProvider provider_order_totals_keep_payment_method_title
	 */
	public function test_order_totals_keep_payment_method_title( string $payment_method, array $payment_method_details ) {
		$order = $this->create_link_order( $payment_method_details );
		$order->set_payment_method( $payment_method );
		$order->save();

		$totals = $order->get_order_item_totals();

		$this->assertSame( 'Link', $totals['payment_method']['value'] );
	}

	public function provider_order_totals_keep_payment_method_title(): array {
		return [
			'unknown funding source group' => [
				'woocommerce_payments',
				[
					'type' => 'link',
					'link' => [ 'funding_source_group' => 'lfsg_004' ],
				],
			],
			'no funding source group'      => [ 'woocommerce_payments', [ 'type' => 'link' ] ],
			'other gateway'                => [ 'cod', self::BANK_FUNDED_LINK_DETAILS ],
		];
	}

	/**
	 * Builds a Link order on the card gateway with the given stored payment method details.
	 *
	 * @param array $payment_method_details The charge's payment method details.
	 * @return WC_Order
	 */
	private function create_link_order( array $payment_method_details ) {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_payment_method_title( 'Link' );
		WC_Payments::get_order_service()->store_payment_method_details( $order, $payment_method_details );
		$order->save();

		return $order;
	}

	public function test_show_lpm_payment_method_name() {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_account_country' )->willReturn( 'SG' );

		$payment_method = $this->createMock( UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturn( 'GrabPay' );
		$payment_method->method( 'get_id' )->willReturn( 'grabpay' );
		$payment_method->method( 'get_icon' )->willReturn( '/grabpay.svg' );
		$payment_method->method( 'get_dark_icon' )->willReturn( '/grabpay.svg' );

		$result = $this->payments_order_success_page->show_lpm_payment_method_name( $gateway, $payment_method );

		$this->assertStringContainsString( 'wc-payment-gateway-method-logo-wrapper', $result );
		$this->assertStringContainsString( 'alt="GrabPay"', $result );
		$this->assertStringContainsString( 'title="GrabPay"', $result );
		$this->assertStringContainsString( 'src="/grabpay.svg"', $result );
	}

	public function test_show_lpm_payment_method_name_with_dark_icon() {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_account_country' )->willReturn( 'NL' );

		$payment_method = $this->createMock( UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturn( 'iDEAL' );
		$payment_method->method( 'get_id' )->willReturn( 'ideal' );
		$payment_method->method( 'get_icon' )->willReturn( '/ideal.svg' );
		$payment_method->method( 'get_dark_icon' )->willReturn( '/ideal-dark.svg' );

		$result = $this->payments_order_success_page->show_lpm_payment_method_name( $gateway, $payment_method );

		$this->assertStringContainsString( 'src="/ideal.svg"', $result );
		$this->assertStringContainsString( 'data-dark-src="/ideal-dark.svg"', $result );
	}

	public function test_show_lpm_payment_method_name_uses_account_country_for_title() {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_account_country' )->willReturn( 'GB' );

		$payment_method = $this->createMock( UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturnMap( [ [ 'GB', false, 'Onelink' ] ] );
		$payment_method->method( 'get_id' )->willReturn( 'link' );
		$payment_method->method( 'get_icon' )->willReturn( 'https://example.com/onelink.svg' );
		$payment_method->method( 'get_dark_icon' )->willReturn( 'https://example.com/onelink.svg' );

		$result = $this->payments_order_success_page->show_lpm_payment_method_name( $gateway, $payment_method );

		$this->assertStringContainsString( 'alt="Onelink"', $result );
		$this->assertStringContainsString( 'title="Onelink"', $result );
	}

	public function test_show_lpm_payment_method_name_icon_not_found() {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_account_country' )->willReturn( 'SG' );

		$payment_method = $this->createMock( UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturn( 'GrabPay' );
		$payment_method->method( 'get_id' )->willReturn( 'grabpay' );
		$payment_method->method( 'get_icon' )->willReturn( '' );
		$payment_method->method( 'get_dark_icon' )->willReturn( '' );

		$result = $this->payments_order_success_page->show_lpm_payment_method_name( $gateway, $payment_method, true );

		$this->assertFalse( $result );
	}

	/**
	 * Builds an order marked as paid through WooPay and opens its order received page with a valid key.
	 *
	 * @param string $status           The order status.
	 * @param string $intention_status WooPayments' intent status for the order; empty for none.
	 * @return WC_Order
	 */
	private function open_order_received_for_woopay_order( $status, $intention_status = Intent_Status::SUCCEEDED ) {
		$order = new WC_Order();
		$order->set_status( $status );
		$order->set_payment_method( 'bacs' );
		$order->set_total( '50' );
		$order->add_meta_data( 'is_woopay', '1', true );
		if ( $intention_status ) {
			$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, $intention_status );
		}
		$order->save();

		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order->get_order_key();

		return $order;
	}

	public function test_woopay_order_skips_login_check_after_payment() {
		$this->open_order_received_for_woopay_order( 'processing' );

		$this->assertFalse( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	public function test_woopay_order_skips_login_check_when_authorized_only() {
		// Manual capture leaves a paid WooPay order on hold.
		$this->open_order_received_for_woopay_order( 'on-hold', Intent_Status::REQUIRES_CAPTURE );

		$this->assertFalse( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	/**
	 * An order that still needs payment keeps the login check, whichever unpaid status it holds.
	 * All three statuses reach the guard through the same needs_payment() clause.
	 *
	 * @dataProvider provider_unpaid_order_statuses
	 */
	public function test_woopay_order_keeps_login_check_while_unpaid( string $status ) {
		$this->open_order_received_for_woopay_order( $status );

		$this->assertTrue( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	public function provider_unpaid_order_statuses(): array {
		return [
			'pending'        => [ 'pending' ],
			'failed'         => [ 'failed' ],
			'checkout-draft' => [ 'checkout-draft' ],
		];
	}

	public function test_woopay_order_keeps_login_check_when_paid_by_another_gateway() {
		$this->open_order_received_for_woopay_order( Order_Status::PROCESSING, '' );

		$this->assertTrue( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	public function test_woopay_order_keeps_login_check_when_cancelled_after_a_declined_payment() {
		$this->open_order_received_for_woopay_order( Order_Status::CANCELLED, Intent_Status::REQUIRES_PAYMENT_METHOD );

		$this->assertTrue( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	public function test_replace_order_received_text_for_failed_orders_with_failed_status() {
		$order = new WC_Order();
		$order->set_status( 'failed' );
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_total( '50' ); // Ensure order needs payment.
		$order->save();

		// Set up global wp query vars and valid order key.
		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order->get_order_key();

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertStringContainsString( 'Unfortunately, your order has failed', $result );
		$this->assertStringContainsString( wc_get_checkout_url(), $result );
	}

	public function test_replace_order_received_text_for_failed_orders_with_redirect_payment_failed_intent() {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments_wechat_pay' );
		$order->set_total( '50' ); // Ensure order needs payment.
		$order->add_meta_data( '_intent_id', 'pi_123' );
		$order->save();

		// Set up global wp query vars and valid order key.
		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order->get_order_key();

		// Mock the Get_Intention request.
		$mock_intent = WC_Helper_Intention::create_intention(
			[
				'id'                 => 'pi_123',
				'status'             => 'requires_payment_method',
				'last_payment_error' => [ 'message' => 'Payment failed' ],
			]
		);

		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_123' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertStringContainsString( 'Unfortunately, your order has failed', $result );
		$this->assertStringContainsString( wc_get_checkout_url(), $result );
	}

	public function test_replace_order_received_text_for_non_failed_order() {
		$order = new WC_Order();
		$order->set_status( Order_Status::PROCESSING );
		$order->set_payment_method( 'bacs' );
		$order->set_total( '50' );
		$order->save();

		// Set up global wp query vars and valid order key.
		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order->get_order_key();

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertEquals( $original_text, $result );
	}

	public function test_replace_order_received_text_for_invalid_order() {
		// Set up global wp query vars with invalid order ID.
		global $wp;
		$wp->query_vars['order-received'] = 999999;

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertEquals( $original_text, $result );
	}

	/**
	 * @dataProvider provider_invalid_order_keys
	 */
	public function test_replace_order_received_text_for_failed_orders_with_invalid_order_key( $order_key ) {
		$order = new WC_Order();
		$order->set_status( 'failed' );
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_total( '50' );
		$order->save();

		// Set up global wp query vars with invalid order key.
		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		$_GET['key']                      = $order_key;

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertEquals( $original_text, $result );
	}

	/**
	 * @dataProvider provider_invalid_order_keys
	 */
	public function test_woopay_order_keeps_login_check_with_invalid_order_key( $order_key ) {
		$this->open_order_received_for_woopay_order( 'processing' );
		$_GET['key'] = $order_key;

		$this->assertTrue( $this->payments_order_success_page->determine_woopay_order_received_verify_known_shoppers( true ) );
	}

	public function provider_invalid_order_keys(): array {
		return [
			'wrong key'          => [ 'wc_order_INVALID' ],
			'array from the URL' => [ [ 'wc_order_INVALID' ] ],
		];
	}

	public function test_replace_order_received_text_for_failed_orders_with_missing_order_key() {
		$order = new WC_Order();
		$order->set_status( 'failed' );
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_total( '50' );
		$order->save();

		// Set up global wp query vars without order key.
		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		unset( $_GET['key'] );

		$original_text = 'Thank you. Your order has been received.';
		$result        = $this->payments_order_success_page->replace_order_received_text_for_failed_orders( $original_text );

		$this->assertEquals( $original_text, $result );
	}

	public function test_show_express_checkout_payment_method_name_uses_account_country() {
		$this->set_account_country( 'GB' );
		$order = new WC_Order();
		$order->add_meta_data( 'last4', '4242' );

		$icon_url = 'https://example.com/onelink.svg';

		$payment_method = $this->createMock( \WCPay\Payment_Methods\UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturnMap( [ [ 'GB', false, 'Onelink' ] ] );
		$payment_method->method( 'get_icon' )->willReturnMap( [ [ 'GB', $icon_url ] ] );
		$payment_method->method( 'get_dark_icon' )->willReturnMap( [ [ 'GB', $icon_url ] ] );

		$original_map = $this->get_payment_method_map();
		$this->set_payment_method_map( array_merge( $original_map, [ 'link' => $payment_method ] ) );

		$result = $this->payments_order_success_page->show_express_checkout_payment_method_name( $order, 'link' );

		$this->set_payment_method_map( $original_map );

		$this->assertStringContainsString( 'img alt="Onelink" src="' . $icon_url . '"', $result );
	}

	public function test_show_card_payment_method_name_without_card_brand_uses_account_country() {
		$this->set_account_country( 'GB' );
		$order = new WC_Order();

		$payment_method = $this->createMock( \WCPay\Payment_Methods\UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturnMap( [ [ 'GB', false, 'Onelink' ] ] );

		$result = $this->payments_order_success_page->show_card_payment_method_name( $order, $payment_method );

		$this->assertSame( 'Onelink', $result );
	}

	public function test_show_express_checkout_payment_method_name_amazon_pay_with_last4() {
		$order = new WC_Order();
		$order->add_meta_data( 'last4', '4242' );
		$order->set_payment_method( 'woocommerce_payments_amazon_pay' );

		$payment_method = $this->createMock( \WCPay\Payment_Methods\UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturn( 'Amazon Pay' );
		$payment_method->method( 'get_icon' )->willReturn( 'amazon-pay.svg' );
		$payment_method->method( 'get_dark_icon' )->willReturn( 'amazon-pay.svg' );

		$original_map = $this->get_payment_method_map();
		$this->set_payment_method_map( array_merge( $original_map, [ 'amazon_pay' => $payment_method ] ) );

		$result = $this->payments_order_success_page->show_express_checkout_payment_method_name( $order, 'amazon_pay' );

		$this->set_payment_method_map( $original_map );

		$this->assertStringContainsString( 'wc-payment-gateway-method-logo-wrapper', $result );
		$this->assertStringContainsString( 'amazon', strtolower( $result ) );
		$this->assertStringContainsString( '•••', $result );
		$this->assertStringContainsString( '4242', $result );
	}

	public function test_show_express_checkout_payment_method_name_amazon_pay_without_last4() {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments_amazon_pay' );

		$payment_method = $this->createMock( \WCPay\Payment_Methods\UPE_Payment_Method::class );
		$payment_method->method( 'get_title' )->willReturn( 'Amazon Pay' );
		$payment_method->method( 'get_icon' )->willReturn( 'amazon-pay.svg' );
		$payment_method->method( 'get_dark_icon' )->willReturn( 'amazon-pay.svg' );

		$original_map = $this->get_payment_method_map();
		$this->set_payment_method_map( array_merge( $original_map, [ 'amazon_pay' => $payment_method ] ) );

		$result = $this->payments_order_success_page->show_express_checkout_payment_method_name( $order, 'amazon_pay' );

		$this->set_payment_method_map( $original_map );

		$this->assertStringContainsString( 'wc-payment-gateway-method-logo-wrapper', $result );
		$this->assertStringNotContainsString( '•••', $result );
	}
}
