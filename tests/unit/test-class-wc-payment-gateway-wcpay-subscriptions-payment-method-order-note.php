<?php
/**
 * Class WC_Payment_Gateway_WCPay_Subscriptions_Payment_Method_Order_Note_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Session_Rate_Limiter;

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Subscriptions_Payment_Method_Order_Note_Test extends WCPAY_UnitTestCase {
	const USER_ID           = 1;
	const CUSTOMER_ID       = 'cus_mock';
	const PAYMENT_METHOD_ID = 'pm_mock';
	const CHARGE_ID         = 'ch_mock';
	const PAYMENT_INTENT_ID = 'pi_mock';
	const SETUP_INTENT_ID   = 'seti_mock';

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay_Subscriptions_Compat
	 */
	private $wcpay_gateway;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock WC_Payments_Token_Service.
	 *
	 * @var WC_Payments_Token_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_token_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Action_Scheduler_Service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * Mock Session_Rate_Limiter.
	 *
	 * @var Session_Rate_Limiter|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_session_rate_limiter;

	/**
	 * Mock WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_order_service;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Last saved renewal linked to the subscription.
	 *
	 * @var WC_Order
	 */
	private $renewal_order;

	public function set_up() {
		parent::set_up();

		wp_set_current_user( self::USER_ID );

		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( Currency_Code::UNITED_STATES_DOLLAR );

		$this->mock_customer_service = $this->getMockBuilder( 'WC_Payments_Customer_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_token_service = $this->getMockBuilder( 'WC_Payments_Token_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_action_scheduler_service = $this->getMockBuilder( 'WC_Payments_Action_Scheduler_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_session_rate_limiter = $this->getMockBuilder( Session_Rate_Limiter::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_order_service = $this->getMockBuilder( 'WC_Payments_Order_Service' )
			->disableOriginalConstructor()
			->getMock();

		$mock_dpps = $this->createMock( Duplicate_Payment_Prevention_Service::class );

		$mock_payment_method = $this->getMockBuilder( UPE_Payment_Method::class )
			->setConstructorArgs( [ $this->mock_token_service, CardDefinition::class ] )
			->onlyMethods( [ 'is_subscription_item_in_cart' ] )
			->getMock();

		$this->wcpay_gateway = new \WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$mock_payment_method,
			[ 'card' => $mock_payment_method ],
			$this->mock_order_service,
			$mock_dpps,
			$this->createMock( WC_Payments_Localization_Service::class ),
			$this->createMock( WC_Payments_Fraud_Service::class ),
			$this->createMock( Duplicates_Detection_Service::class ),
			$this->mock_session_rate_limiter
		);

		$this->renewal_order = new WC_Order();
		$this->renewal_order->set_customer_id( self::USER_ID );
		$this->renewal_order->save();

		$this->subscription = new WC_Subscription();
		$this->subscription->set_last_order( $this->renewal_order->get_id() );

		$this->post_payment_token_parameter  = 'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token';
		$this->post_payment_method_parameter = 'wcpay-payment-method';
	}

	/**
	 * Save a card with the last four digits the title case needs.
	 *
	 * @param string $payment_method Payment method reference.
	 * @param string $last4 Last four digits of the card number.
	 * @param string $card_type Card brand.
	 */
	private function save_card( string $payment_method, string $last4, string $card_type = 'visa' ): WC_Payment_Token_CC {
		$card = new WC_Payment_Token_CC();
		$card->set_token( $payment_method );
		$card->set_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$card->set_user_id( self::USER_ID );
		$card->set_card_type( $card_type );
		$card->set_last4( $last4 );
		$card->set_expiry_month( '6' );
		$card->set_expiry_year( '2099' );
		$card->save();
		return $card;
	}

	public function test_non_wcpay_old_and_new_payment_methods() {
		$this->renewal_order->add_payment_token( $this->save_card( 'pm_previous', '1122' ) );
		$this->renewal_order->add_payment_token( $this->save_card( 'pm_latest', '3344' ) );

		$old_payment_method_title = 'old_payment_method_title';
		$old_payment_method       = 'non-wc-pay';
		$new_payment_method_title = 'new_payment_method_title';
		$new_payment_method       = 'non-wc-pay';

		$filtered_old_payment_method_title = (string) apply_filters( 'woocommerce_subscription_note_old_payment_method_title', $old_payment_method_title, $old_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$filtered_new_payment_method_title = (string) apply_filters( 'woocommerce_subscription_note_new_payment_method_title', $new_payment_method_title, $new_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertEquals( $filtered_old_payment_method_title, $old_payment_method_title );
		$this->assertEquals( $filtered_new_payment_method_title, $new_payment_method_title );
	}

	/**
	 * Case: Same payment method, different last 4, new payment is saved.
	 * expect old and new title to be modified. Subscription order is updated.
	 */
	public function test_subscriptions_order_using_saved_payment() {
		$earliest_card = $this->save_card( 'pm_earliest', '9999' );
		$previous_card = $this->save_card( 'pm_previous', '1122' );
		$selected_card = $this->save_card( 'pm_selected', '3344' );

		// This card belongs to the customer but is outside the renewal's history.
		$this->save_card( 'pm_unrelated', '5566' );
		$this->renewal_order->add_payment_token( $earliest_card );
		$this->renewal_order->add_payment_token( $previous_card );
		$this->renewal_order->add_payment_token( $selected_card );

		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$new_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'cc';
		$new_payment_method_title = 'cc';

		$this->subscription->update_meta_data( '_old_payment_method', $old_payment_method );
		$this->subscription->update_meta_data( '_old_payment_method_title', $old_payment_method_title );
		$this->subscription->set_payment_method( $new_payment_method );
		$this->subscription->set_payment_method_title( $new_payment_method_title );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $selected_card->get_id();

		$old_payment_method_title_modified = (string) apply_filters( 'woocommerce_subscription_note_old_payment_method_title', $old_payment_method_title, $old_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$new_payment_method_title_modified = (string) apply_filters( 'woocommerce_subscription_note_new_payment_method_title', $new_payment_method_title, $new_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertStringContainsString( '1122', $old_payment_method_title_modified );
		$this->assertStringContainsString( '3344', $new_payment_method_title_modified );
	}

	/**
	 * Case: same payment method, different last 4, new payment is *not*
	 * saved. expect api call called once and both old and new title to be
	 * modified. Subscription order is updated.
	 */
	public function test_subscriptions_order_using_new_payment_method() {
		$previous_card = $this->save_card( 'pm_previous', '1122' );
		$selected_card = $this->save_card( 'pm_selected', '3344' );
		$this->renewal_order->add_payment_token( $previous_card );
		$this->renewal_order->add_payment_token( $selected_card );

		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$new_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'cc';
		$new_payment_method_title = 'cc';

		$payment_method_id                             = 'test-payment-method-id';
		$_POST[ $this->post_payment_token_parameter ]  = '';
		$_POST[ $this->post_payment_method_parameter ] = $payment_method_id;
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'card' => [
						'last4' => '5566',
					],
				]
			);
		$old_payment_method_title_modified = (string) apply_filters( 'woocommerce_subscription_note_old_payment_method_title', $old_payment_method_title, $old_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$new_payment_method_title_modified = $this->apply_note_filter_on_test_gateway(
			'woocommerce_subscription_note_new_payment_method_title',
			'get_specific_new_payment_method_title',
			$new_payment_method_title,
			$new_payment_method,
			$this->subscription
		);
		$this->assertStringContainsString( '1122', $old_payment_method_title_modified );
		$this->assertStringContainsString( '5566', $new_payment_method_title_modified );
	}

	/**
	 * Case: same payment method, different last 4, new payment is *not*
	 * saved. expect api call called once and both old and new title to be
	 * modified. Subscription order is updated. Payment method is flagged to
	 * be changed.
	 */
	public function test_subscriptions_order_using_new_payment_method_flagged_as_change() {
		$previous_card = $this->save_card( 'pm_previous', '1122' );
		$selected_card = $this->save_card( 'pm_selected', '3344' );

		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$new_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'cc';
		$new_payment_method_title = 'cc';

		$payment_method_id                             = 'test-payment-method-id';
		$_POST[ $this->post_payment_token_parameter ]  = '';
		$_POST[ $this->post_payment_method_parameter ] = $payment_method_id;

		// Simulate is_changing_payment_method_for_subscription being true.
		$_GET['change_payment_method'] = 10;
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		// is_changing_payment_method_for_subscription flow expects WC_Order
		// instance to create Payment_Information instance from. However our
		// mock WC_Subscription is not inherited from WC_Order, therefore we
		// provide a separate mock instance for this test case.
		$mock_subscription = $this->createMock( WC_Order::class );
		$mock_subscription->expects( $this->once() )
			->method( 'get_payment_tokens' )
			->will( $this->returnValue( [ $previous_card->get_id(), $selected_card->get_id() ] ) );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'card' => [
						'last4' => '5566',
					],
				]
			);

		$old_payment_method_title_modified = $this->wcpay_gateway->get_specific_old_payment_method_title( $old_payment_method_title, $old_payment_method, $mock_subscription );
		$new_payment_method_title_modified = $this->wcpay_gateway->get_specific_new_payment_method_title( $new_payment_method_title, $new_payment_method, $mock_subscription );
		$this->assertStringContainsString( '1122', $old_payment_method_title_modified );
		$this->assertStringContainsString( '5566', $new_payment_method_title_modified );

		// If previous method tokens are unavailable, payment method title
		// should not change.
		$mock_subscription = $this->createMock( WC_Order::class );
		$mock_subscription->expects( $this->once() )
			->method( 'get_payment_tokens' )
			->will( $this->returnValue( [ $previous_card->get_id() ] ) );

		$old_payment_method_title_modified = $this->wcpay_gateway->get_specific_old_payment_method_title( $old_payment_method_title, $old_payment_method, $mock_subscription );
		$this->assertEquals( $old_payment_method_title, $old_payment_method_title_modified );
	}

	/**
	 * Case: different payment method. expect both old and new title not
	 * modified.
	 */
	public function test_new_payment_method_non_wc_pay() {
		$previous_card = $this->save_card( 'pm_previous', '1122' );
		$selected_card = $this->save_card( 'pm_selected', '3344' );
		$this->renewal_order->add_payment_token( $previous_card );
		$this->renewal_order->add_payment_token( $selected_card );

		$old_payment_method_title = 'cc';
		$new_payment_method_title = 'cc';

		$old_payment_method = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$new_payment_method = 'non-wc-pay';
		$this->subscription->update_meta_data( '_old_payment_method', $old_payment_method );
		$this->subscription->set_payment_method( $new_payment_method );
		$old_payment_method_title_modified = (string) apply_filters( 'woocommerce_subscription_note_old_payment_method_title', $old_payment_method_title, $old_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$new_payment_method_title_modified = (string) apply_filters( 'woocommerce_subscription_note_new_payment_method_title', $new_payment_method_title, $new_payment_method, $this->subscription ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertStringContainsString( '1122', $old_payment_method_title_modified );
		$this->assertEquals( $new_payment_method_title, $new_payment_method_title_modified );
	}

	public function test_amazon_pay_old_payment_method_displays_email() {
		$old_token = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_1', self::USER_ID, 'customer@example.com' );

		$newer_token = $this->save_card( 'pm_card_new', '9999' );

		$this->renewal_order->add_payment_token( $old_token );
		$this->renewal_order->add_payment_token( $newer_token );

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			'Amazon Pay',
			'woocommerce_payments_amazon_pay',
			$this->subscription
		);

		$this->assertStringContainsString( '***omer@example.com', $old_payment_method_title_modified );
		$this->assertStringContainsString( 'Amazon Pay', $old_payment_method_title_modified );
	}

	public function test_amazon_pay_new_saved_payment_method_displays_email() {
		$amazon_pay_gateway_id = 'woocommerce_payments_amazon_pay';

		$this->renewal_order->add_payment_token( $this->save_card( 'pm_previous', '3344' ) );

		$new_token = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_1', self::USER_ID, 'buyer@amazon.com' );
		$this->renewal_order->set_payment_method( $amazon_pay_gateway_id );
		$this->renewal_order->set_payment_method_title( 'Amazon Pay' );

		$_POST['payment_method']                                    = $amazon_pay_gateway_id;
		$_POST[ 'wc-' . $amazon_pay_gateway_id . '-payment-token' ] = $new_token->get_id();

		$new_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_new_payment_method_title',
			'Amazon Pay',
			$amazon_pay_gateway_id,
			$this->subscription
		);

		$this->assertStringContainsString( '***uyer@amazon.com', $new_payment_method_title_modified );
		$this->assertStringContainsString( 'Amazon Pay', $new_payment_method_title_modified );
	}

	public function test_switching_from_card_to_amazon_pay() {
		$amazon_pay_gateway_id    = 'woocommerce_payments_amazon_pay';
		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'Credit card';
		$new_payment_method_title = 'Amazon Pay';

		$previous_card = $this->save_card( 'pm_previous', '3344' );
		$this->renewal_order->add_payment_token( $previous_card );
		$new_token = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_1', self::USER_ID, 'switcher@test.com' );
		$this->renewal_order->add_payment_token( $new_token );

		$_POST['payment_method']                                    = $amazon_pay_gateway_id;
		$_POST[ 'wc-' . $amazon_pay_gateway_id . '-payment-token' ] = $new_token->get_id();

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			$old_payment_method_title,
			$old_payment_method,
			$this->subscription
		);
		$new_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_new_payment_method_title',
			$new_payment_method_title,
			$amazon_pay_gateway_id,
			$this->subscription
		);

		// Old should show card last4.
		$this->assertStringContainsString( '3344', $old_payment_method_title_modified );
		// New should show Amazon Pay email.
		$this->assertStringContainsString( '***cher@test.com', $new_payment_method_title_modified );
	}

	public function test_link_old_payment_method_displays_email() {
		$old_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'customer@example.com' );

		$newer_token = $this->save_card( 'pm_card_new', '9999' );

		$this->renewal_order->add_payment_token( $old_token );
		$this->renewal_order->add_payment_token( $newer_token );

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			'Link',
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		$this->assertStringContainsString( '***omer@example.com', $old_payment_method_title_modified );
		$this->assertStringContainsString( 'Link', $old_payment_method_title_modified );
	}

	public function test_link_new_saved_payment_method_displays_email() {
		$this->renewal_order->add_payment_token( $this->save_card( 'pm_previous', '3344' ) );

		$new_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'buyer@link.com' );
		$this->renewal_order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->renewal_order->set_payment_method_title( 'Link' );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $new_token->get_id();

		$new_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_new_payment_method_title',
			'Link',
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		$this->assertStringContainsString( '***uyer@link.com', $new_payment_method_title_modified );
		$this->assertStringContainsString( 'Link', $new_payment_method_title_modified );
	}

	public function test_switching_from_card_to_link() {
		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'Credit card';
		$new_payment_method_title = 'Link';

		$previous_card = $this->save_card( 'pm_previous', '3344' );
		$this->renewal_order->add_payment_token( $previous_card );
		$new_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'switcher@test.com' );
		$this->renewal_order->add_payment_token( $new_token );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $new_token->get_id();

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			$old_payment_method_title,
			$old_payment_method,
			$this->subscription
		);
		$new_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_new_payment_method_title',
			$new_payment_method_title,
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		// Old should show card last4.
		$this->assertStringContainsString( '3344', $old_payment_method_title_modified );
		// New should show Link email.
		$this->assertStringContainsString( '***cher@test.com', $new_payment_method_title_modified );
	}

	public function test_switching_from_link_to_card_uses_link_title_even_when_gateway_says_card() {
		// WC Subscriptions passes the gateway title ("Card") as the default, not "Link".
		// Our filter should produce "Link (email)" regardless.
		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'Card';

		$link_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'linker@test.com' );
		$card_token = $this->save_card( 'pm_card_new', '7777' );

		$this->renewal_order->add_payment_token( $link_token );
		$this->renewal_order->add_payment_token( $card_token );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $card_token->get_id();

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			$old_payment_method_title,
			$old_payment_method,
			$this->subscription
		);

		// Should say "Link (email)" not "Card (email)".
		$this->assertStringContainsString( 'Link', $old_payment_method_title_modified );
		$this->assertStringContainsString( '***nker@test.com', $old_payment_method_title_modified );
		$this->assertStringNotContainsString( 'Card (', $old_payment_method_title_modified );
	}

	public function test_switching_from_link_to_card() {
		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'Link';
		$new_payment_method_title = 'Credit card';

		// Record the Link payment followed by the new card.
		$link_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'linker@test.com' );
		$card_token = $this->save_card( 'pm_card_new', '7777' );

		$this->renewal_order->add_payment_token( $link_token );
		$this->renewal_order->add_payment_token( $card_token );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $card_token->get_id();

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			$old_payment_method_title,
			$old_payment_method,
			$this->subscription
		);
		$new_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_new_payment_method_title',
			$new_payment_method_title,
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		// Old should show Link email.
		$this->assertStringContainsString( '***nker@test.com', $old_payment_method_title_modified );
		// New should show card brand and last4, not "Credit card ending in".
		$this->assertStringContainsString( 'Visa', $new_payment_method_title_modified );
		$this->assertStringContainsString( '7777', $new_payment_method_title_modified );
	}

	/**
	 * Regression test: when $default is "Link" (subscription's stored title) but the
	 * actual token is a CC, the note should show "Visa ending in XXXX" not "Link ending in XXXX".
	 */
	public function test_cc_token_with_link_default_uses_card_brand_not_link() {
		$old_payment_method       = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$old_payment_method_title = 'Link';

		// Simulate: subscription had Link, but the second-to-last token is a CC
		// (e.g., from a prior card payment before the Link payment was set up).
		$card_token_old = $this->save_card( 'pm_card_old', '4242' );
		$card_token_new = $this->save_card( 'pm_card_new', '8888', 'mastercard' );

		$this->renewal_order->add_payment_token( $card_token_old );
		$this->renewal_order->add_payment_token( $card_token_new );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $card_token_new->get_id();

		$old_payment_method_title_modified = (string) apply_filters( // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
			'woocommerce_subscription_note_old_payment_method_title',
			$old_payment_method_title,
			$old_payment_method,
			$this->subscription
		);

		// Should say "Visa ending in 4242", NOT "Link ending in 4242".
		$this->assertStringContainsString( 'Visa', $old_payment_method_title_modified );
		$this->assertStringContainsString( '4242', $old_payment_method_title_modified );
		$this->assertStringNotContainsString( 'Link', $old_payment_method_title_modified );
	}

	public function test_link_old_payment_method_uses_onelink_for_gb_account() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( \WCPay\Constants\Country_Code::UNITED_KINGDOM );

		$old_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'customer@example.com' );

		$newer_token = $this->save_card( 'pm_card_new', '9999' );

		$this->renewal_order->add_payment_token( $old_token );
		$this->renewal_order->add_payment_token( $newer_token );

		$old_payment_method_title_modified = $this->apply_note_filter_on_test_gateway(
			'woocommerce_subscription_note_old_payment_method_title',
			'get_specific_old_payment_method_title',
			'Link',
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		$this->assertStringContainsString( '***omer@example.com', $old_payment_method_title_modified );
		$this->assertStringContainsString( 'Onelink', $old_payment_method_title_modified );
	}

	public function test_link_new_saved_payment_method_uses_onelink_for_gb_account() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( \WCPay\Constants\Country_Code::UNITED_KINGDOM );

		$this->renewal_order->add_payment_token( $this->save_card( 'pm_previous', '3344' ) );

		$new_token = WC_Helper_Token::create_link_token( 'pm_link_1', self::USER_ID, 'buyer@link.com' );
		$this->renewal_order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->renewal_order->set_payment_method_title( 'Link' );

		$_POST['payment_method']                      = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ $this->post_payment_token_parameter ] = $new_token->get_id();

		$new_payment_method_title_modified = $this->apply_note_filter_on_test_gateway(
			'woocommerce_subscription_note_new_payment_method_title',
			'get_specific_new_payment_method_title',
			'Link',
			WC_Payment_Gateway_WCPay::GATEWAY_ID,
			$this->subscription
		);

		$this->assertStringContainsString( '***uyer@link.com', $new_payment_method_title_modified );
		$this->assertStringContainsString( 'Onelink', $new_payment_method_title_modified );
	}

	/**
	 * Run the registered note filter against the gateway with the test account or API response.
	 *
	 * @param string $hook Note filter.
	 * @param string $method Gateway callback.
	 * @param mixed  ...$args Arguments sent by Subscriptions.
	 * @return string The updated note title.
	 */
	private function apply_note_filter_on_test_gateway( string $hook, string $method, ...$args ): string {
		$slot = WC_Subscriptions::find_gateway_hook_slot( $hook, $method );
		$this->assertNotNull( $slot );

		$original     = $GLOBALS['wp_filter'][ $hook ];
		$fixture_hook = clone $original;
		$fixture_hook->callbacks[10][ $slot ]['function'] = [ $this->wcpay_gateway, $method ];
		$GLOBALS['wp_filter'][ $hook ]                    = $fixture_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Keep the registered hook intact.

		try {
			return (string) apply_filters( $hook, ...$args ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		} finally {
			$GLOBALS['wp_filter'][ $hook ] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original hook.
		}
	}
}
