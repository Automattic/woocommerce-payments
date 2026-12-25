<?php
/**
 * Class WC_Payment_Gateway_WCPay_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Base_Constant;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Service\Level3Service;
use WCPay\Internal\Service\OrderService;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\Session_Rate_Limiter;

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Subscriptions_Test extends WCPAY_UnitTestCase {
	const USER_ID           = 1;
	const CUSTOMER_ID       = 'cus_mock';
	const PAYMENT_METHOD_ID = 'pm_mock';
	const CHARGE_ID         = 'ch_mock';
	const PAYMENT_INTENT_ID = 'pi_mock';
	const SETUP_INTENT_ID   = 'seti_mock';
	const SUBSCRIPTION_ID   = 123;

	const PREVIOUS_CUSTOMER_ID   = 'cus_previous_owner';
	const CARD_OWNER_CUSTOMER_ID = 'cus_card_owner';

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay_Subscriptions_Compat
	 */
	private $wcpay_gateway;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock WC_Payments_Token_Service.
	 *
	 * @var WC_Payments_Token_Service|MockObject
	 */
	private $mock_token_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Action_Scheduler_Service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service|MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * Mock Session_Rate_Limiter.
	 *
	 * @var Session_Rate_Limiter|MockObject
	 */
	private $mock_session_rate_limiter;

	/**
	 * WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * Duplicate_Payment_Prevention_Service instance.
	 *
	 * @var Duplicate_Payment_Prevention_Service|MockObject
	 */
	private $mock_dpps;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * WC_Payments_Localization_Service instance.
	 *
	 * @var WC_Payments_Localization_Service|MockObject
	 */
	private $mock_localization_service;

	/**
	 * Mock Fraud Service.
	 *
	 * @var WC_Payments_Fraud_Service|MockObject;
	 */
	private $mock_fraud_service;

	/**
	 * Mock Duplicates Detection Service.
	 *
	 * @var Duplicates_Detection_Service
	 */
	private $mock_duplicates_detection_service;

	/**
	 * The database cache to restore after a test that stands in for a request WooPay signed.
	 *
	 * @var WCPay\Database_Cache
	 */
	private $database_cache;

	/**
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $original_gateway;

	/**
	 * @var bool|null
	 */
	private $original_cart_contains_subscription;

	public function set_up() {
		parent::set_up();
		$this->original_cart_contains_subscription = WC_Subscriptions_Cart::cart_contains_subscription();

		$this->database_cache = WC_Payments::get_database_cache();

		wp_set_current_user( self::USER_ID );

		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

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

		$this->order_service = new WC_Payments_Order_Service( $this->mock_api_client );

		$this->mock_dpps = $this->createMock( Duplicate_Payment_Prevention_Service::class );

		$this->mock_localization_service         = $this->createMock( WC_Payments_Localization_Service::class );
		$this->mock_fraud_service                = $this->createMock( WC_Payments_Fraud_Service::class );
		$this->mock_duplicates_detection_service = $this->createMock( Duplicates_Detection_Service::class );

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
			$this->order_service,
			$this->mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_session_rate_limiter
		);
		$this->wcpay_gateway->init_hooks();
		$this->original_gateway = WC_Payments::get_gateway();
		WC_Payments::set_gateway( $this->wcpay_gateway );

		// Mock the level3 service to always return an empty array.
		$mock_level3_service = $this->createMock( Level3Service::class );
		$mock_level3_service->expects( $this->any() )
			->method( 'get_data_from_order' )
			->willReturn( [] );
		wcpay_get_test_container()->replace( Level3Service::class, $mock_level3_service );

		// Mock the order service to always return an empty array for meta.
		$mock_order_service = $this->createMock( OrderService::class );
		$mock_order_service->expects( $this->any() )
			->method( 'get_payment_metadata' )
			->willReturn( [] );
		wcpay_get_test_container()->replace( OrderService::class, $mock_order_service );
	}

	public function tear_down() {
		WC_Subscriptions::set_wcs_get_subscriptions_for_order( null );
		WC_Subscriptions::set_wcs_is_subscription( null );
		WC_Subscriptions::set_wcs_get_subscription( null );
		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order( null );
		WC_Subscriptions::wcs_cart_contains_renewal( null );
		WC_Subscriptions::wcs_cart_contains_resubscribe( null );
		unset( $_POST['is-woopay-preflight-check'] );
		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
		WC_Payments::set_database_cache( $this->database_cache );
		WC_Payments::set_gateway( $this->original_gateway );
		WC_Subscriptions_Cart::set_cart_contains_subscription( $this->original_cart_contains_subscription );

		parent::tear_down();
	}

	public static function tear_down_after_class() {
		wcpay_get_test_container()->reset_all_replacements();
		parent::tear_down_after_class();
	}

	/**
	 * Returns a custom wp_die handler that prevents script termination.
	 *
	 * @return string The handler function name.
	 */
	public function get_ajax_wp_die_handler() {
		return [ $this, 'ajax_wp_die_handler' ];
	}

	/**
	 * Custom wp_die handler that does nothing (prevents script termination).
	 *
	 * @param string $message The die message.
	 */
	public function ajax_wp_die_handler( $_unused_message ) {
		// Do nothing - prevents wp_die from terminating the test.
	}

	public function test_add_token_to_order_should_add_token_to_subscriptions() {
		$original_order = WC_Helper_Order::create_order( self::USER_ID );
		$subscriptions  = [
			WC_Helper_Order::create_order( self::USER_ID ),
			WC_Helper_Order::create_order( self::USER_ID ),
			WC_Helper_Order::create_order( self::USER_ID ),
		];
		$orders         = array_merge( [ $original_order ], $subscriptions );

		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$token = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );

		$this->wcpay_gateway->add_token_to_order( $original_order, $token );

		foreach ( $orders as $order ) {
			$payment_methods = $order->get_payment_tokens();
			$this->assertEquals( $token->get_id(), end( $payment_methods ) );
		}
	}

	public function test_add_token_to_order_should_add_to_end_of_array() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$this->mock_wcs_get_subscriptions_for_order( [] );
		$tokens = [
			WC_Helper_Token::create_token( 'new_payment_method_1', self::USER_ID ),
			WC_Helper_Token::create_token( 'new_payment_method_2', self::USER_ID ),
		];

		foreach ( $tokens as $token ) {
			$this->wcpay_gateway->add_token_to_order( $order, $token );
			$payment_methods = $order->get_payment_tokens();
			$this->assertEquals( $token->get_id(), end( $payment_methods ) );
		}
		$this->assertCount( count( $tokens ), $order->get_payment_tokens() );
	}

	public function test_add_token_to_order_should_add_existing_tokens() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$this->mock_wcs_get_subscriptions_for_order( [] );
		$tokens = [
			WC_Helper_Token::create_token( 'new_payment_method_1', self::USER_ID ),
			WC_Helper_Token::create_token( 'new_payment_method_2', self::USER_ID ),
		];
		$tokens = array_merge( $tokens, $tokens );

		foreach ( $tokens as $token ) {
			$this->wcpay_gateway->add_token_to_order( $order, $token );
			$payment_methods = $order->get_payment_tokens();
			$this->assertEquals( $token->get_id(), end( $payment_methods ) );
		}
		$this->assertCount( count( $tokens ), $order->get_payment_tokens() );
	}

	public function test_update_failing_payment_method_copies_last_method_from_renewal() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method_1', self::USER_ID ) );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method_2', self::USER_ID ) );

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$payment_methods = $subscription->get_payment_tokens();
		$this->assertCount( 1, $payment_methods );
		$token = WC_Payment_Tokens::get( end( $payment_methods ) );
		$this->assertEquals( 'new_payment_method_2', $token->get_token() );
	}

	public function test_update_failing_payment_method_copies_customer_id_from_renewal() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$subscription->update_meta_data( '_stripe_customer_id', 'cus_stale' );
		$subscription->save();
		$renewal_order->update_meta_data( '_stripe_customer_id', 'cus_renewal' );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID ) );
		$renewal_order->save();

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$this->assertSame( 'cus_renewal', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertContains(
			'WooPayments changed the Stripe customer ID from cus_stale to cus_renewal to match the payment method.',
			wp_list_pluck( wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ), 'content' )
		);
	}

	public function test_update_failing_payment_method_does_not_add_note_when_customer_id_is_unchanged() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$subscription->update_meta_data( '_stripe_customer_id', 'cus_same' );
		$subscription->save();
		$renewal_order->update_meta_data( '_stripe_customer_id', 'cus_same' );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID ) );
		$renewal_order->save();

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ) );
	}

	public function test_update_failing_payment_method_keeps_customer_id_if_renewal_has_none() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$subscription->update_meta_data( '_stripe_customer_id', 'cus_existing' );
		$subscription->save();
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID ) );

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$this->assertSame( 'cus_existing', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ) );
	}

	public function test_update_failing_payment_method_does_not_copy_method_if_renewal_has_no_method() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = $this->createMock( WC_Order::class );

		$renewal_order->expects( $this->once() )
			->method( 'get_payment_tokens' )
			->willReturn( [] );

		$renewal_order->expects( $this->once() )
			->method( 'add_order_note' )
			->with( 'Unable to update subscription payment method: No valid payment token or method found.' );

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$this->assertCount( 0, $subscription->get_payment_tokens() );
	}

	public function test_update_failing_payment_method_does_not_copy_method_if_token_does_not_exist() {
		$subscription  = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$token = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );
		$token->delete();

		$this->wcpay_gateway->update_failing_payment_method( $subscription, $renewal_order );

		$this->assertCount( 0, $subscription->get_payment_tokens() );
	}

	public function test_scheduled_subscription_payment() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );
		$this->mock_wcs_get_subscriptions_for_renewal_order( [ new WC_Subscription() ] );

		$payment = $this->send_scheduled_renewal( $order );

		$this->assertArrayNotHasKey( 'setup_future_usage', $payment );
		$order_id = $payment['metadata']['order_id'] ?? null;
		if ( is_int( $order_id ) || is_string( $order_id ) ) {
			$order_id = ltrim( (string) $order_id, '0' );
		}
		$this->assertSame( (string) $order->get_id(), $order_id );
		$this->assertSame( 'recurring', $payment['metadata']['payment_type'] );

		$stored_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $stored_order->get_status() );
		$this->assertTrue( $stored_order->is_paid() );
		$this->assertSame( 'pi_mock', $stored_order->get_transaction_id() );
		$this->assertSame( 'pi_mock', $stored_order->get_meta( '_intent_id', true ) );
		$this->assertSame( 'ch_mock', $stored_order->get_meta( '_charge_id', true ) );
		$this->assertSame( 'txn_mock', $stored_order->get_meta( '_wcpay_payment_transaction_id', true ) );
	}

	public function test_scheduled_subscription_payment_repairs_missing_renewal_token_from_parent_order() {
		$parent_order  = $this->create_order_without_items();
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );
		$token         = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$user          = get_user_by( 'id', self::USER_ID );

		$this->order_service->set_payment_method_id_for_order( $parent_order, self::PAYMENT_METHOD_ID );

		$mock_subscription = new WC_Subscription();
		$mock_subscription->set_parent( $parent_order );
		$mock_subscription->set_customer_id( $user->ID );

		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => $mock_subscription ] );
		$this->mock_wcs_get_subscriptions_for_order( [] );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( self::USER_ID )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( self::CUSTOMER_ID );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( self::PAYMENT_METHOD_ID );

		$request->expects( $this->once() )
			->method( 'set_cvc_confirmation' )
			->with( null );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( 5000 )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_currency_code' )
			->with( 'usd' )
			->willReturn( $request );

		$request->expects( $this->never() )
			->method( 'setup_future_usage' );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'set_off_session' )
			->with( true );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_customer_service
			->expects( $this->any() )
			->method( 'update_customer_for_user' )
			->willReturn( self::CUSTOMER_ID );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertContains( $token->get_id(), $renewal_order->get_payment_tokens() );
		$this->assertEquals( 'processing', wc_get_order( $renewal_order->get_id() )->get_status() );
	}

	/**
	 * Repairing a renewal token must not disturb the other subscriptions created by the same
	 * checkout. Two subscriptions on different schedules share one parent order, and each may
	 * have been pointed at a different saved card by the customer since. Recovering the parent
	 * order's payment method for one of them must not silently re-point the others.
	 */
	public function test_scheduled_subscription_payment_repair_does_not_retoken_sibling_subscriptions() {
		$parent_order  = $this->create_order_without_items();
		$renewal_order = $this->create_order_without_items();
		$token         = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$sibling_token = WC_Helper_Token::create_token( 'pm_sibling_choice', self::USER_ID );
		$user          = get_user_by( 'id', self::USER_ID );

		$this->order_service->set_payment_method_id_for_order( $parent_order, self::PAYMENT_METHOD_ID );

		$renewing_subscription = $this->getMockBuilder( WC_Subscription::class )
			->onlyMethods( [ 'add_order_note' ] )
			->getMock();
		$renewing_subscription->set_parent( $parent_order );
		$renewing_subscription->set_customer_id( $user->ID );
		$renewing_subscription
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				sprintf(
					'The saved payment method for this subscription was missing, so WooPayments restored %s from the original order to complete the renewal.',
					$token->get_display_name()
				)
			);

		// A sibling subscription from the same checkout, deliberately pointed at another card.
		$sibling_subscription = new WC_Subscription();
		$sibling_subscription->set_parent( $parent_order );
		$sibling_subscription->set_customer_id( $user->ID );
		$sibling_subscription->set_payment_tokens( [ $sibling_token->get_id() ] );

		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => $renewing_subscription ] );

		// Mirror production: only the parent order resolves to the two sibling subscriptions.
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function ( $order_id ) use ( $parent_order, $renewing_subscription, $sibling_subscription ) {
				return $parent_order->get_id() === $order_id
					? [
						'1' => $renewing_subscription,
						'2' => $sibling_subscription,
					]
					: [];
			}
		);

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$this->mock_customer_service
			->method( 'update_customer_for_user' )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'set_amount' )->willReturn( $request );
		$request->method( 'set_currency_code' )->willReturn( $request );
		$request->method( 'format_response' )->willReturn( WC_Helper_Intention::create_intention() );

		$parent_tokens_before = $parent_order->get_payment_tokens();

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		// The repair itself must still happen, otherwise the sibling assertion below is vacuous.
		$this->assertContains( $token->get_id(), $renewal_order->get_payment_tokens() );
		$this->assertContains( $token->get_id(), $renewing_subscription->get_payment_tokens() );
		$this->assertSame(
			$parent_tokens_before,
			$parent_order->get_payment_tokens(),
			'The historical parent order must remain a read-only recovery source.'
		);

		$this->assertSame(
			[ $sibling_token->get_id() ],
			$sibling_subscription->get_payment_tokens(),
			'The sibling subscription must keep the card the customer chose for it.'
		);

		$renewal_notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );
		$this->assertContains(
			'Recovered missing subscription payment method token from the parent order.',
			$renewal_notes
		);
	}

	public function test_scheduled_subscription_payment_syncs_renewal_customer_id_after_subscription_repair() {
		// A renewal created before the subscription's customer was repaired, retried with the admin order action.
		$subscription  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_card_owner' );

		$this->assertContains(
			'WooPayments changed the Stripe customer ID from cus_previous_owner to cus_card_owner to match the payment method.',
			wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' )
		);
	}

	public function test_scheduled_subscription_payment_syncs_customer_id_of_renewal_left_from_unlinked_stripe_billing_subscription() {
		// The renewal kept _wcpay_subscription_id from before its subscription was unlinked from Stripe Billing.
		$subscription  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->update_meta_data( '_wcpay_subscription_id', 'sub_unlinked' );
		$renewal_order->save();
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		// The Stripe Billing check needs a WC_Subscription, which the test helper doesn't make a WC_Order, so it
		// gets the unlinked subscription and the customer sync gets the order standing in for it.
		$unlinked_subscription = new WC_Subscription();
		$unlinked_subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$calls = 0;
		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			static function () use ( &$calls, $unlinked_subscription, $subscription ) {
				return 1 === ++$calls ? [ $unlinked_subscription ] : [ $subscription ];
			}
		);

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_card_owner' );
	}

	public function test_scheduled_subscription_payment_keeps_renewal_customer_id_when_card_belongs_to_it() {
		// The subscription moved to another customer, but this renewal still holds the previous owner's card.
		$subscription  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::PREVIOUS_CUSTOMER_ID );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_previous_owner' );
	}

	public function test_scheduled_subscription_payment_keeps_renewal_customer_id_when_owner_customer_differs_from_subscription() {
		// The card owner's current customer is neither the renewal's nor the subscription's, so it may not own the card.
		$subscription  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_recreated' );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_previous_owner' );
	}

	public function test_scheduled_subscription_payment_does_not_look_up_customer_when_renewal_matches_subscription() {
		$subscription  = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_previous_owner' );
	}

	public function test_scheduled_subscription_payment_syncs_renewal_customer_id_from_a_later_subscription() {
		$unrelated_subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$repaired_subscription  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order          = $this->create_renewal_order_with_customer_id( [ $unrelated_subscription, $repaired_subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_card_owner' );
	}

	public function test_scheduled_subscription_payment_keeps_renewal_customer_id_when_subscription_mode_differs() {
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription->update_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? 'prod' : 'test' );
		$subscription->save();

		// An unpaid renewal order has no mode of its own until it is paid, so its subscription's mode is used.
		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_previous_owner' );
	}

	public function test_scheduled_subscription_payment_uses_mode_of_a_later_subscription_when_the_first_has_none() {
		$subscription_without_mode  = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription_in_other_mode = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription_in_other_mode->update_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? 'prod' : 'test' );
		$subscription_in_other_mode->save();

		$renewal_order = $this->create_renewal_order_with_customer_id( [ $subscription_without_mode, $subscription_in_other_mode ], self::PREVIOUS_CUSTOMER_ID );
		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->charge_renewal_order_expecting_customer( $renewal_order, 'cus_previous_owner' );
	}

	public function test_scheduled_subscription_payment_with_saved_customer_id() {
		$saved_customer_id = self::CUSTOMER_ID . '_old';

		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );

		$token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$renewal_order->add_payment_token( $token );

		$this->order_service->set_customer_id_for_order( $renewal_order, $saved_customer_id );

		$mock_subscription = new WC_Subscription();

		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => $mock_subscription ] );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( $saved_customer_id );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( self::PAYMENT_METHOD_ID );

		$request->expects( $this->once() )
			->method( 'set_cvc_confirmation' )
			->with( null );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( 5000 )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_currency_code' )
			->with( 'usd' )
			->willReturn( $request );

		$request->expects( $this->never() )
			->method( 'setup_future_usage' );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'set_off_session' )
			->with( true );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'update_customer_for_user' );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'processing', $renewal_order->get_status() );
	}

	public function test_scheduled_subscription_payment_retries_stale_customer_with_user_customer() {
		list( $renewal_order, $subscription ) = $this->create_renewal_with_stale_customer();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( self::USER_ID )
			->willReturn( self::CUSTOMER_ID );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'recreate_customer_for_user' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'set_customer' )
			->withConsecutive( [ 'cus_stale' ], [ 'cus_mock' ] );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException( new API_Exception( 'No such customer: cus_stale', 'resource_missing', 400 ) ),
				WC_Helper_Intention::create_intention()
			);

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'processing', $renewal_order->get_status() );
		$this->assertEquals( 'cus_mock', $renewal_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( 'cus_mock', $subscription->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_scheduled_subscription_payment_repairs_stale_customer_when_retry_is_processing() {
		list( $renewal_order, $subscription ) = $this->create_renewal_with_stale_customer();

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException( new API_Exception( 'No such customer: cus_stale', 'resource_missing', 400 ) ),
				WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::PROCESSING ] )
			);

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'cus_mock', $subscription->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_scheduled_subscription_payment_keeps_stale_customer_on_sibling_with_another_card() {
		list( $renewal_order, $subscription ) = $this->create_renewal_with_stale_customer();

		$sibling = new WC_Subscription();
		$sibling->add_payment_token( WC_Helper_Token::create_token( 'pm_sibling', self::USER_ID ) );
		$sibling->update_meta_data( '_stripe_customer_id', 'cus_stale' );
		$this->mock_wcs_get_subscriptions_for_renewal_order(
			[
				'1' => $subscription,
				'2' => $sibling,
			]
		);

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException( new API_Exception( 'No such customer: cus_stale', 'resource_missing', 400 ) ),
				WC_Helper_Intention::create_intention()
			);

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'cus_mock', $subscription->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( 'cus_stale', $sibling->get_meta( '_stripe_customer_id', true ) );
	}

	/**
	 * @dataProvider provider_absent_or_stale_user_customer
	 */
	public function test_scheduled_subscription_payment_rethrows_when_user_customer_is_absent_or_stale( $user_customer_id ) {
		list( $renewal_order, $subscription ) = $this->create_renewal_with_stale_customer();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( $user_customer_id );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'recreate_customer_for_user' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'No such customer: cus_stale', 'resource_missing', 400 ) );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );
		$this->assertEquals( 'cus_stale', $subscription->get_meta( '_stripe_customer_id', true ) );
	}

	public function provider_absent_or_stale_user_customer() {
		return [
			'absent' => [ null ],
			'stale'  => [ 'cus_stale' ],
		];
	}

	public function test_scheduled_subscription_payment_keeps_stale_customer_when_retry_fails() {
		list( $renewal_order, $subscription ) = $this->create_renewal_with_stale_customer();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException( new API_Exception( 'No such customer: cus_stale', 'resource_missing', 400 ) ),
				$this->throwException( new API_Exception( 'The PaymentMethod does not belong to the Customer you supplied.', 'invalid_request_error', 400 ) )
			);

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );
		$this->assertEquals( 'cus_stale', $renewal_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( 'cus_stale', $subscription->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_scheduled_subscription_payment_fails_when_token_is_missing() {
		$renewal_order = $this->create_order_without_items();

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );
	}

	public function test_scheduled_subscription_payment_fails_when_token_is_invalid() {
		$renewal_order = $this->create_order_without_items();

		$token = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );
		$token->delete();

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );
	}

	public function test_scheduled_subscription_payment_fails_when_payment_processing_fails() {
		$renewal_order = $this->create_order_without_items();

		$token = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );

		$mock_subscription = new WC_Subscription();

		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return [ '1' => $mock_subscription ];
			}
		);

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willThrowException( new API_Exception( 'Error', 'error', 500 ) );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );
	}

	public function test_scheduled_subscription_payment_fails_when_payment_processing_fails_non_usd() {
		$renewal_order = $this->create_order_without_items();

		$token = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );
		$renewal_order->set_currency( Currency_Code::EURO );

		$mock_subscription = new WC_Subscription();

		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return [ '1' => $mock_subscription ];
			}
		);

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willThrowException( new API_Exception( 'Error', 'error', 500 ) );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $renewal_order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertEquals( 'failed', $renewal_order->get_status() );
		$this->assertStringContainsString( 'failed', $latest_wcpay_note->content );
		$this->assertStringContainsString( wc_price( $renewal_order->get_total(), [ 'currency' => 'EUR' ] ), $latest_wcpay_note->content );
	}

	public function test_scheduled_subscription_payment_normalizes_unusable_pm_error_by_code() {
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'Raw platform error text', 'payment_method_no_longer_available', 400 ) );

		$this->assertStringContainsString( 'A new payment method is required', $note );
		$this->assertStringNotContainsString( 'Raw platform error text', $note );
	}

	public function test_scheduled_subscription_payment_normalizes_detached_payment_method_message() {
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'The provided PaymentMethod was detached from a Customer. It may not be used again.', 'invalid_request_error', 400 ) );

		$this->assertStringContainsString( 'A new payment method is required', $note );
	}

	public function test_scheduled_subscription_payment_normalizes_must_save_payment_method_message() {
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'You must save this PaymentMethod to a customer before you can update it', 'invalid_request_error', 400 ) );

		$this->assertStringContainsString( 'A new payment method is required', $note );
	}

	public function test_scheduled_subscription_payment_normalizes_unusable_pm_message_case_insensitively() {
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'no such paymentmethod: pm_123', 'invalid_request_error', 400 ) );

		$this->assertStringContainsString( 'A new payment method is required', $note );
	}

	public function test_scheduled_subscription_payment_keeps_raw_message_for_unrelated_error() {
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'Your card was declined', 'card_declined', 402 ) );

		$this->assertStringContainsString( 'Your card was declined', $note );
		$this->assertStringNotContainsString( 'A new payment method is required', $note );
	}

	public function test_scheduled_subscription_payment_keeps_raw_message_for_resource_missing_non_payment_method() {
		// `resource_missing` is generic (e.g. a missing customer); it must not be treated as an unusable
		// payment method. The payment-method case is covered by the `No such PaymentMethod` message instead.
		$note = $this->get_failed_renewal_note_for_exception( new API_Exception( 'No such customer: cus_123', 'resource_missing', 400 ) );

		$this->assertStringContainsString( 'No such customer', $note );
		$this->assertStringNotContainsString( 'A new payment method is required', $note );
	}

	public function test_scheduled_subscription_payment_unusable_pm_note_names_the_payment_method() {
		$renewal_order = $this->create_order_without_items();
		$token         = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );

		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => new WC_Subscription() ] );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willThrowException( new API_Exception( 'Raw platform error text', 'payment_method_no_longer_available', 400 ) );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$notes = wc_get_order_notes(
			[
				'order_id' => $renewal_order->get_id(),
				'limit'    => 1,
			]
		);

		// The note names the failed payment method (its display name), matching how WCPay renders methods elsewhere.
		$this->assertStringContainsString( $token->get_display_name(), $notes[0]->content );
		$this->assertStringContainsString( 'A new payment method is required', $notes[0]->content );
	}

	public function test_scheduled_subscription_payment_adds_mandate() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		$parent_order = new WC_Order();
		$parent_order->update_meta_data( '_stripe_mandate_id', 'mandate_india' );
		$parent_order->save();
		$subscription = new WC_Subscription();
		$subscription->set_parent( $parent_order );
		$this->mock_wcs_get_subscriptions_for_renewal_order( [ $subscription ] );

		$payment = $this->send_scheduled_renewal( $order );

		$this->assertSame( 'mandate_india', $payment['mandate'] ?? null );
	}

	/**
	 * Run the real request and decode the local processor reply for one renewal.
	 *
	 * @param WC_Order $order Renewal order.
	 * @return array Payment parameters sent to the processor.
	 */
	private function send_scheduled_renewal( WC_Order $order ): array {
		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( 1 )
			->willReturn( self::CUSTOMER_ID );
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturn( self::CUSTOMER_ID );

		$intent = [
			'id'             => self::PAYMENT_INTENT_ID,
			'customer'       => self::CUSTOMER_ID,
			'payment_method' => self::PAYMENT_METHOD_ID,
			'amount'         => 5000,
			'currency'       => 'usd',
			'created'        => 1653073538,
			'status'         => Intent_Status::SUCCEEDED,
			'client_secret'  => 'cs_mock',
			'metadata'       => [ 'order_key' => $order->get_order_key() ],
			'charges'        => [
				'total_count' => 1,
				'data'        => [
					[
						'id'                     => self::CHARGE_ID,
						'amount'                 => 5000,
						'amount_captured'        => 5000,
						'application_fee_amount' => 0,
						'currency'               => 'usd',
						'created'                => 1653073538,
						'status'                 => Intent_Status::SUCCEEDED,
						'captured'               => true,
						'paid'                   => true,
						'payment_intent'         => self::PAYMENT_INTENT_ID,
						'payment_method_details' => [
							'type' => Payment_Method::CARD,
							'card' => [
								'brand' => 'visa',
								'last4' => '4242',
							],
						],
						'balance_transaction'    => [ 'id' => 'txn_mock' ],
					],
				],
			],
		];

		$sent = [];
		/** @var WC_Payments_Http&\PHPUnit\Framework\MockObject\MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->expects( $this->once() )->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent, $intent ) {
				$sent[] = [ $request['method'], wp_parse_url( $request['url'], PHP_URL_PATH ), json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( $intent ),
				];
			}
		);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name ) use ( $api_client, $http ) {
				return Create_And_Confirm_Intention::class === $class_name ? new Create_And_Confirm_Intention( $api_client, $http ) : $request;
			},
			10,
			2
		);

		$container              = wcpay_get_test_container();
		$original_order_service = $container->get( OrderService::class );
		$container->reset_replacement( OrderService::class );
		try {
			$this->wcpay_gateway->scheduled_subscription_payment( $order->get_total(), $order );
		} finally {
			$container->replace( OrderService::class, $original_order_service );
		}

		$this->assertCount( 1, $sent );
		[ $method, $path, $payment ] = $sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertStringEndsWith( '/wcpay/intentions', $path );
		$this->assertSame( 5000, $payment['amount'] );
		$this->assertSame( 'usd', $payment['currency'] );
		$this->assertSame( 'pm_mock', $payment['payment_method'] );
		$this->assertSame( 'cus_mock', $payment['customer'] );
		$this->assertSame( 'automatic', $payment['capture_method'] );
		$this->assertSame( 'true', $payment['confirm'] ?? null );
		$this->assertSame( 'true', $payment['off_session'] ?? null );
		$this->assertContains( $payment['cvc_confirmation'] ?? null, [ null, '' ] );

		return $payment;
	}

	public function test_subscription_payment_method_filter_bypass_other_payment_methods() {
		$subscription              = WC_Helper_Order::create_order( self::USER_ID );
		$payment_method_to_display = $this->wcpay_gateway->maybe_render_subscription_payment_method( 'Via Crypto Currency', $subscription );
		$this->assertEquals( 'Via Crypto Currency', $payment_method_to_display );
	}

	public function test_subscription_payment_method_filter_adds_card_details() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( WC_Helper_Token::create_token( 'new_payment_method_1', self::USER_ID ) );

		$last_token = WC_Helper_Token::create_token( 'new_payment_method_2', self::USER_ID );
		$subscription->add_payment_token( $last_token );

		$payment_method_to_display = $this->wcpay_gateway->maybe_render_subscription_payment_method( 'Via Credit card', $subscription );
		$this->assertEquals( $last_token->get_display_name(), $payment_method_to_display );
	}

	public function test_link_subscription_payment_method_display_overrides_card() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );

		$link_token = WC_Helper_Token::create_link_token( 'pm_link_123', self::USER_ID, 'test@example.com' );
		$subscription->add_payment_token( $link_token );

		$result = $this->wcpay_gateway->maybe_override_link_subscription_payment_method_display( 'Card', $subscription );
		$this->assertEquals( $link_token->get_display_name(), $result );
	}

	public function test_link_subscription_payment_method_display_skips_card_tokens() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );

		$card_token = WC_Helper_Token::create_token( 'pm_card_123', self::USER_ID );
		$subscription->add_payment_token( $card_token );

		$result = $this->wcpay_gateway->maybe_override_link_subscription_payment_method_display( 'Card', $subscription );
		$this->assertEquals( 'Card', $result );
	}

	public function test_link_subscription_payment_method_display_skips_other_gateways() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( 'other_gateway' );

		$result = $this->wcpay_gateway->maybe_override_link_subscription_payment_method_display( 'Via Other', $subscription );
		$this->assertEquals( 'Via Other', $result );
	}

	public function test_display_save_payment_method_checkbox_for_subs_cart() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$this->assertFalse( $this->wcpay_gateway->display_save_payment_method_checkbox( true ) );
	}

	public function test_display_save_payment_method_checkbox_for_subs_change() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$this->mock_wcs_is_subscription( true );

		$_GET = [ 'change_payment_method' => 10 ];
		$this->assertFalse( $this->wcpay_gateway->display_save_payment_method_checkbox( true ) );
	}

	public function test_display_save_payment_method_checkbox_for_returns_display() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$this->mock_wcs_is_subscription( false );

		$this->assertTrue( $this->wcpay_gateway->display_save_payment_method_checkbox( true ) );
	}

	public function test_is_payment_recurring_returns_true_for_renewal_order() {
		// A renewal order is not matched by wcs_order_contains_subscription()'s default order
		// types ('parent', 'resubscribe', 'switch'), but a customer manually paying it through
		// the checkout must still be treated as recurring so the card is saved. See WOOPMNT-2882.
		$renewal_order = new WC_Order();
		$renewal_id    = $renewal_order->save();
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return false;
			}
		);
		WC_Subscriptions::wcs_order_contains_renewal(
			static function ( $related_order = null ) use ( $renewal_id ) {
				$id = $related_order instanceof WC_Order ? $related_order->get_id() : $related_order;
				return ( is_int( $id ) || is_string( $id ) ) && ltrim( (string) $id, '0' ) === (string) $renewal_id;
			}
		);

		$incoming_get = $_GET;
		try {
			$_GET = [];
			$this->assertTrue( $this->wcpay_gateway->is_payment_recurring( $renewal_id ) );
		} finally {
			$_GET = $incoming_get;
		}
	}

	public function test_is_payment_recurring_returns_true_for_subscription_order() {
		$_GET = [];
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return true;
			}
		);
		WC_Subscriptions::wcs_order_contains_renewal(
			function () {
				return false;
			}
		);

		$this->assertTrue( $this->wcpay_gateway->is_payment_recurring( 123 ) );
	}

	public function test_is_payment_recurring_returns_false_for_regular_order() {
		$_GET = [];
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return false;
			}
		);
		WC_Subscriptions::wcs_order_contains_renewal(
			function () {
				return false;
			}
		);

		$this->assertFalse( $this->wcpay_gateway->is_payment_recurring( 123 ) );
	}

	public function test_add_subscription_payment_meta_adds_active_token() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );

		$token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$subscription->add_payment_token( $token );

		$payment_meta = $this->wcpay_gateway->add_subscription_payment_meta( [], $subscription );

		$this->assertEquals(
			[
				'wc_order_tokens' => [
					'token' => [
						'label' => 'Saved payment method',
						'value' => strval( $token->get_id() ),
					],
				],
			],
			$payment_meta[ $this->wcpay_gateway->id ]
		);
	}

	public function test_add_subscription_payment_meta_adds_empty_string() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );

		$payment_meta = $this->wcpay_gateway->add_subscription_payment_meta( [], $subscription );

		$this->assertEquals(
			[
				'wc_order_tokens' => [
					'token' => [
						'label' => 'Saved payment method',
						'value' => '',
					],
				],
			],
			$payment_meta[ $this->wcpay_gateway->id ]
		);
	}

	public function test_validate_subscription_payment_meta_success() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		// The validate method doesn't return/does anything when the payment_meta is valid,
		// but we need to assert something to avoid PHPUnit's risky test warning.
		$this->assertNull(
			$this->wcpay_gateway->validate_subscription_payment_meta(
				$this->wcpay_gateway->id,
				[ 'wc_order_tokens' => [ 'token' => [ 'value' => strval( $token->get_id() ) ] ] ],
				$subscription
			)
		);
	}

	public function test_validate_subscription_payment_meta_skips_wrong_gateway() {
		// The validate method doesn't return/does anything when the payment_meta is valid,
		// but we need to assert something to avoid PHPUnit's risky test warning.
		$this->assertNull(
			$this->wcpay_gateway->validate_subscription_payment_meta(
				'some_random_gateway',
				[],
				null
			)
		);
	}

	public function test_validate_subscription_payment_meta_no_payment_method() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'A customer saved payment method was not selected for this order.' );

		$subscription = WC_Helper_Order::create_order( self::USER_ID );

		$this->wcpay_gateway->validate_subscription_payment_meta(
			$this->wcpay_gateway->id,
			[ 'wc_order_tokens' => [ 'token' => [ 'value' => '' ] ] ],
			$subscription
		);
	}

	public function test_validate_subscription_payment_meta_invalid_token() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'The saved payment method selected is invalid or does not exist.' );

		$subscription = WC_Helper_Order::create_order( self::USER_ID );

		$this->wcpay_gateway->validate_subscription_payment_meta(
			$this->wcpay_gateway->id,
			[ 'wc_order_tokens' => [ 'token' => [ 'value' => '158651' ] ] ],
			$subscription
		);
	}

	public function test_validate_subscription_payment_meta_another_user_token() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'The saved payment method selected does not belong to this order\'s customer.' );

		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID + 1 );

		$this->wcpay_gateway->validate_subscription_payment_meta(
			$this->wcpay_gateway->id,
			[ 'wc_order_tokens' => [ 'token' => [ 'value' => strval( $token->get_id() ) ] ] ],
			$subscription
		);
	}

	public function test_save_meta_in_order_tokens_adds_token_to_order() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $token->get_id() ) );
		$subscription_tokens = $subscription->get_payment_tokens();
		$this->assertEquals( $token->get_id(), end( $subscription_tokens ) );
	}

	public function test_save_meta_in_order_tokens_skips_wrong_table_name() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'post_meta', 'token', strval( $token->get_id() ) );
		$this->assertCount( 0, $subscription->get_payment_tokens() );
	}

	public function test_save_meta_in_order_tokens_wrong_meta_key() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'payment_method_id', strval( $token->get_id() ) );
		$this->assertCount( 0, $subscription->get_payment_tokens() );
	}

	public function test_save_meta_in_order_tokens_wrong_token_id() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $token->get_id() + 200 ) );
		$this->assertCount( 0, $subscription->get_payment_tokens() );
	}

	public function test_save_meta_in_order_tokens_sets_card_owner_customer_id_when_card_changes() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$subscription->add_payment_token( WC_Helper_Token::create_token( 'pm_previous_card', self::USER_ID + 1 ) );
		$new_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( 1 )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_card_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertContains(
			'WooPayments changed the Stripe customer ID from cus_previous_owner to cus_card_owner to match the payment method.',
			wp_list_pluck( wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ), 'content' )
		);
	}

	public function test_save_meta_in_order_tokens_does_not_add_note_when_customer_id_already_matches() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$new_token    = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_card_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_when_card_is_unchanged() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$subscription->add_payment_token( $token );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_when_subscription_mode_differs() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$subscription->update_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? 'prod' : 'test' );
		$subscription->save();
		$new_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_when_parent_order_mode_differs() {
		$this->mock_wcs_is_subscription( true );
		$parent_order = WC_Helper_Order::create_order( self::USER_ID );
		$parent_order->update_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? 'prod' : 'test' );
		$parent_order->save();

		// Like a subscription bought at checkout: no mode of its own, the parent order has it.
		$subscription = new class() extends WC_Order {
			/**
			 * @var WC_Order
			 */
			public $parent_order;

			public function get_parent() {
				return $this->parent_order;
			}
		};

		$subscription->parent_order = $parent_order;
		$subscription->set_customer_id( self::USER_ID );
		$subscription->update_meta_data( '_stripe_customer_id', self::PREVIOUS_CUSTOMER_ID );
		$subscription->save();
		$new_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_sets_card_owner_customer_id_when_mode_matches() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$subscription->update_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' );
		$subscription->save();
		$new_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CARD_OWNER_CUSTOMER_ID );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_card_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_on_renewal_order() {
		$this->mock_wcs_is_subscription( false );
		$renewal_order = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'pm_failed_card', self::USER_ID ) );
		$subscription_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		// Subscriptions' wcs_copy_payment_method_to_order() saves the subscription's card on an unpaid renewal,
		// which reaches this method through wcs_save_other_payment_meta. append_payment_meta() has already given
		// the renewal its subscription's customer.
		$this->wcpay_gateway->save_meta_in_order_tokens( $renewal_order, 'wc_order_tokens', 'token', strval( $subscription_token->get_id() ) );

		$renewal_order_tokens = wc_get_order( $renewal_order->get_id() )->get_payment_tokens();
		$this->assertSame( $subscription_token->get_id(), end( $renewal_order_tokens ) );
		$this->assertSame( 'cus_previous_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_on_stripe_billing_subscription() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$subscription->update_meta_data( '_wcpay_subscription_id', 'sub_mock' );
		$subscription->save();
		$new_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_when_card_owner_has_no_customer() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$new_token    = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( null );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $subscription->get_id() ] ) );
	}

	public function test_save_meta_in_order_tokens_keeps_customer_id_when_card_has_no_owner() {
		$this->mock_wcs_is_subscription( true );
		$subscription = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$new_token    = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, 0 );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'get_customer_id_by_user_id' );

		$this->wcpay_gateway->save_meta_in_order_tokens( $subscription, 'wc_order_tokens', 'token', strval( $new_token->get_id() ) );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $subscription->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	/**
	 * Creates an order standing in for a subscription, with a stored Stripe customer ID.
	 *
	 * @param string $customer_id The Stripe customer ID to store.
	 *
	 * @return WC_Order
	 */
	private function create_subscription_with_customer_id( string $customer_id ): WC_Order {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->update_meta_data( '_stripe_customer_id', $customer_id );
		$subscription->save();

		return $subscription;
	}

	/**
	 * Creates an unpaid renewal order with a card and a stored Stripe customer ID, related to the given subscriptions.
	 *
	 * @param WC_Order[] $subscriptions The subscriptions the renewal belongs to.
	 * @param string     $customer_id   The Stripe customer ID stored on the renewal.
	 *
	 * @return WC_Order
	 */
	private function create_renewal_order_with_customer_id( array $subscriptions, string $customer_id ): WC_Order {
		$renewal_order = $this->create_subscription_with_customer_id( $customer_id );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		$this->mock_wcs_get_subscriptions_for_renewal_order( $subscriptions );

		return $renewal_order;
	}

	/**
	 * Charges a renewal order and expects the intent to be created with the given Stripe customer.
	 *
	 * @param WC_Order $renewal_order The renewal order to charge.
	 * @param string   $customer_id   The Stripe customer the intent must use.
	 */
	private function charge_renewal_order_expecting_customer( WC_Order $renewal_order, string $customer_id ) {
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( $customer_id );
		$request->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );
	}

	public function test_render_custom_payment_meta_input() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$tokens       = [
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_1', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_2', self::USER_ID ),
		];
		$subscription->add_payment_token( $tokens[0] );
		$subscription->add_payment_token( $tokens[1] );
		WC_Payment_Tokens::set_users_default( self::USER_ID, $tokens[1]->get_id() );

		ob_start();
		try {
			$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', strval( $tokens[0]->get_id() ) );
		} finally {
			$output = ob_get_clean();
		}

		// Check that the output contains the wrapper span with class.
		$this->assertStringContainsString( 'class="wcpay-subscription-payment-method"', $output );
		$this->assertStringContainsString( 'data-wcpay-pm-selector=', $output );
		// Check that the select element is present.
		$this->assertStringContainsString( '<select name="field_id" id="field_id">', $output );
		// Check that both tokens are present as options.
		$this->assertStringContainsString( 'value="' . $tokens[0]->get_id() . '"', $output );
		$this->assertStringContainsString( 'value="' . $tokens[1]->get_id() . '"', $output );
		$document = new DOMDocument();
		$document->loadHTML( $output, LIBXML_NONET );
		$options = new DOMXPath( $document );
		$this->assertSame( 1.0, $options->evaluate( 'count(//select[@id="field_id"]/option[@selected])' ) );
		$this->assertSame( (string) $tokens[0]->get_id(), $options->evaluate( 'string(//select[@id="field_id"]/option[@selected]/@value)' ) );
	}

	public function test_render_custom_payment_meta_input_invalid_value() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$tokens       = [
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_1', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_2', self::USER_ID ),
		];
		$subscription->add_payment_token( $tokens[0] );
		$subscription->add_payment_token( $tokens[1] );

		// Use a numeric token ID that doesn't exist to trigger the placeholder.
		$invalid_token_id = 99999;

		ob_start();
		$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', $invalid_token_id );
		$output = ob_get_clean();

		// Check for the wrapper span and data attributes.
		$this->assertStringContainsString( 'class="wcpay-subscription-payment-method"', $output );
		// Check that the placeholder option is present when value is invalid numeric.
		$this->assertStringContainsString( 'Please select a payment method', $output );
		// Check that both tokens are present as options.
		$this->assertStringContainsString( 'value="' . $tokens[0]->get_id() . '"', $output );
		$this->assertStringContainsString( 'value="' . $tokens[1]->get_id() . '"', $output );
	}

	public function test_render_custom_payment_meta_input_multiple_tokens() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$tokens       = [
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_1', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_2', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_3', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_4', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_5', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_6', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_7', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_8', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_9', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_10', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_11', self::USER_ID ),
		];

		foreach ( $tokens as $token ) {
			$subscription->add_payment_token( $token );
		}

		ob_start();
		$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', '' );
		$output = ob_get_clean();

		// Check for the wrapper span and data attributes.
		$this->assertStringContainsString( 'class="wcpay-subscription-payment-method"', $output );
		// Check that all tokens are present as options.
		foreach ( $tokens as $token ) {
			$this->assertStringContainsString( 'value="' . $token->get_id() . '"', $output );
		}
	}


	public function test_render_custom_payment_meta_input_empty_value() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$tokens       = [
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_1', self::USER_ID ),
			WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID . '_2', self::USER_ID ),
		];
		$subscription->add_payment_token( $tokens[0] );
		$subscription->add_payment_token( $tokens[1] );

		ob_start();
		$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', '' );
		$output = ob_get_clean();

		// Check for the wrapper span and data attributes.
		$this->assertStringContainsString( 'class="wcpay-subscription-payment-method"', $output );
		// Check that both tokens are present as options.
		$this->assertStringContainsString( 'value="' . $tokens[0]->get_id() . '"', $output );
		$this->assertStringContainsString( 'value="' . $tokens[1]->get_id() . '"', $output );
	}

	public function test_render_custom_payment_meta_input_no_customer() {
		$subscription = WC_Helper_Order::create_order( 0 ); // User ID 0 means no customer.

		ob_start();
		$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', '' );
		$output = ob_get_clean();

		// Check that the disabled message is shown.
		$this->assertStringContainsString( 'Please select a customer first', $output );
		$this->assertStringContainsString( 'disabled', $output );
	}

	public function test_render_custom_payment_meta_input_no_payment_methods() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		// Don't add any payment tokens.

		ob_start();
		$this->wcpay_gateway->render_custom_payment_meta_input( $subscription, 'field_id', '' );
		$output = ob_get_clean();

		// Check that the disabled message is shown when customer has no payment methods.
		$this->assertStringContainsString( 'No payment methods found for customer', $output );
		$this->assertStringContainsString( 'disabled', $output );
	}

	public function test_adds_custom_payment_meta_input_using_filter() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		$this->wcpay_gateway->add_subscription_payment_meta( [], $subscription );
		$this->assertTrue( has_action( 'woocommerce_subscription_payment_meta_input_' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '_wc_order_tokens_token' ) );
	}

	public function test_add_payment_method_select_to_subscription_edit_when_subscription() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$this->mock_wcs_is_subscription( true );
		wp_deregister_script( 'WCPAY_SUBSCRIPTION_EDIT_PAGE' );
		wp_dequeue_script( 'WCPAY_SUBSCRIPTION_EDIT_PAGE' );

		do_action( 'woocommerce_admin_order_data_after_billing_address', $subscription );

		$this->assertTrue( wp_script_is( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'registered' ) );
		$this->assertTrue( wp_script_is( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'enqueued' ) );
	}

	public function test_add_payment_method_select_to_subscription_edit_when_order() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$this->mock_wcs_is_subscription( false );
		wp_deregister_script( 'WCPAY_SUBSCRIPTION_EDIT_PAGE' );
		wp_dequeue_script( 'WCPAY_SUBSCRIPTION_EDIT_PAGE' );

		$this->wcpay_gateway->add_payment_method_select_to_subscription_edit( $order );

		$this->assertFalse( wp_script_is( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'registered' ) );
		$this->assertFalse( wp_script_is( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'enqueued' ) );
	}

	public function test_append_payment_meta() {
		$token1 = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$token2 = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( $token1 );

		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->set_payment_method( $this->wcpay_gateway->id );
		$order->add_payment_token( $token2 );

		$payment_meta1 = $this->wcpay_gateway->append_payment_meta( [], $order, $subscription );
		$payment_meta2 = $this->wcpay_gateway->append_payment_meta( [ 'some-key' => 'some-value' ], $order, $subscription );

		$this->assertEquals(
			[
				'wc_order_tokens' => [
					'token' => [
						'label' => 'Saved payment method',
						'value' => $subscription->get_payment_tokens()[0],
					],
				],
			],
			$payment_meta1
		);

		$this->assertEquals(
			[
				'some-key'        => 'some-value',
				'wc_order_tokens' => [
					'token' => [
						'label' => 'Saved payment method',
						'value' => $subscription->get_payment_tokens()[0],
					],
				],
			],
			$payment_meta2
		);
	}

	public function test_append_payment_meta_copies_subscription_customer_id_to_renewal_order() {
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		// A renewal created before the subscription's customer was repaired keeps the old one.
		$renewal_order = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->set_payment_method( $this->wcpay_gateway->id );
		$renewal_order->save();

		$this->wcpay_gateway->append_payment_meta( [], $renewal_order, $subscription );

		$this->assertSame( 'cus_card_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertContains(
			'WooPayments changed the Stripe customer ID from cus_previous_owner to cus_card_owner to match the payment method.',
			wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' )
		);
	}

	public function test_append_payment_meta_keeps_renewal_order_customer_id_when_subscription_has_no_card() {
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->save();

		// With no card to copy, the renewal keeps its own card, so it must keep that card's customer.
		$renewal_order = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->set_payment_method( $this->wcpay_gateway->id );
		$renewal_order->add_payment_token( WC_Helper_Token::create_token( 'pm_renewal_card', self::USER_ID ) );
		$renewal_order->save();

		$this->wcpay_gateway->append_payment_meta( [], $renewal_order, $subscription );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_append_payment_meta_keeps_renewal_order_customer_id_for_stripe_billing_subscription() {
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );
		$subscription->update_meta_data( '_wcpay_subscription_id', 'sub_mock' );
		$subscription->save();

		$renewal_order = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->set_payment_method( $this->wcpay_gateway->id );
		$renewal_order->save();

		$this->wcpay_gateway->append_payment_meta( [], $renewal_order, $subscription );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_append_payment_meta_keeps_renewal_order_customer_id_when_it_matches() {
		$subscription = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		$renewal_order = $this->create_subscription_with_customer_id( self::CARD_OWNER_CUSTOMER_ID );
		$renewal_order->set_payment_method( $this->wcpay_gateway->id );
		$renewal_order->save();

		$this->wcpay_gateway->append_payment_meta( [], $renewal_order, $subscription );

		$this->assertSame( 'cus_card_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ) );
	}

	public function test_append_payment_meta_keeps_renewal_order_customer_id_when_subscription_has_none() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );

		$renewal_order = $this->create_subscription_with_customer_id( self::PREVIOUS_CUSTOMER_ID );
		$renewal_order->set_payment_method( $this->wcpay_gateway->id );
		$renewal_order->save();

		$this->wcpay_gateway->append_payment_meta( [], $renewal_order, $subscription );

		$this->assertSame( 'cus_previous_owner', wc_get_order( $renewal_order->get_id() )->get_meta( '_stripe_customer_id', true ) );
	}

	public function test_append_payment_meta_non_wcpay() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );

		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->set_payment_method( $this->wcpay_gateway->id );

		$payment_meta = $this->wcpay_gateway->append_payment_meta( [ 'something' ], $order, $subscription );

		$this->assertEquals(
			[ 'something' ],
			$payment_meta
		);
	}

	public function test_append_payment_meta_invalid_payment_meta() {
		$subscription = new WC_Order();
		$subscription->set_customer_id( self::USER_ID );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->save();

		$order = new WC_Order();
		$order->set_customer_id( self::USER_ID );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->save();

		$payment_meta = $this->wcpay_gateway->append_payment_meta( 'non-array', $order, $subscription );

		$this->assertSame( 'non-array', $payment_meta );
	}

	public function test_update_subscription_token_from_wcpay_to_wcpay() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token1       = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$token2       = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$subscription->set_payment_method( $this->wcpay_gateway->id );
		$subscription->update_meta_data( '_payment_method_id', $token1->get_token() );
		$subscription->add_payment_token( $token1 );
		$subscription->save();

		$updated             = $this->wcpay_gateway->update_subscription_token( false, $subscription, $token2 );
		$subscription_tokens = $subscription->get_payment_tokens();

		$this->assertSame( $token2->get_id(), end( $subscription_tokens ) );
		$this->assertSame( $updated, true );
		$this->assertSame( $token2->get_token(), $subscription->get_meta_data( '_payment_method_id' )[0]->get_data()['value'] );
	}

	public function test_update_subscription_token_from_non_wcpay_to_wcpay() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$token        = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$subscription->set_payment_method( 'bacs' );
		$subscription->save();

		$updated             = $this->wcpay_gateway->update_subscription_token( false, $subscription, $token );
		$subscription_tokens = $subscription->get_payment_tokens();

		$this->assertSame( $token->get_id(), end( $subscription_tokens ) );
		$this->assertSame( $updated, true );
	}

	public function test_update_subscription_token_not_wcpay() {
		$subscription    = WC_Helper_Order::create_order( self::USER_ID );
		$non_wcpay_token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID, 'not_woocommerce_payments' );

		$updated = $this->wcpay_gateway->update_subscription_token( false, $subscription, $non_wcpay_token );

		$this->assertSame( $updated, false );
	}

	public function test_ajax_get_user_payment_tokens_success() {
		$manager_id  = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		$customer_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		$visa        = WC_Helper_Token::create_token( 'pm_subscription_visa', $customer_id );
		$visa->set_expiry_year( '2032' );
		$visa->save();
		$discover = WC_Helper_Token::create_token( 'pm_subscription_discover', $customer_id );
		$discover->set_card_type( 'discover' );
		$discover->set_last4( '4444' );
		$discover->set_expiry_year( '2033' );
		$discover->save();
		WC_Payment_Tokens::set_users_default( $customer_id, $discover->get_id() );
		WC_Helper_Token::create_amazon_pay_token( 'pm_subscription_amazon_pay', $customer_id );

		$incoming_post    = $_POST;
		$incoming_request = $_REQUEST;
		$incoming_user_id = get_current_user_id();
		$doing_ajax       = static function () {
			return true;
		};
		$die_handler      = function () {
			return $this->get_ajax_wp_die_handler();
		};

		ob_start();
		try {
			wp_set_current_user( $manager_id );
			$_POST    = [
				'user_id' => $customer_id,
				'nonce'   => wp_create_nonce( 'wcpay-subscription-edit' ),
			];
			$_REQUEST = $_POST;
			add_filter( 'wp_doing_ajax', $doing_ajax );
			add_filter( 'wp_die_ajax_handler', $die_handler );

			$this->wcpay_gateway->ajax_get_user_payment_tokens();
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', $doing_ajax );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			wp_set_current_user( $incoming_user_id );
			$_POST    = $incoming_post;
			$_REQUEST = $incoming_request;
		}

		$response = json_decode( $output, true );
		$this->assertTrue( $response['success'] );
		$tokens = array_map(
			static function ( array $token ): array {
				ksort( $token );
				return $token;
			},
			array_column( $response['data']['tokens'], null, 'tokenId' )
		);
		$this->assertCount( 2, $response['data']['tokens'] );
		$this->assertSame(
			[
				'displayName'     => 'Visa ending in 4242 (expires 06/32)',
				'isDefault'       => false,
				'paymentMethodId' => 'pm_subscription_visa',
				'tokenId'         => $visa->get_id(),
			],
			$tokens[ $visa->get_id() ] ?? null
		);
		$this->assertSame(
			[
				'displayName'     => 'Discover ending in 4444 (expires 06/33)',
				'isDefault'       => true,
				'paymentMethodId' => 'pm_subscription_discover',
				'tokenId'         => $discover->get_id(),
			],
			$tokens[ $discover->get_id() ] ?? null
		);
	}

	public function test_ajax_get_user_payment_tokens_no_user() {
		$_POST['user_id']  = 0;
		$_POST['nonce']    = wp_create_nonce( 'wcpay-subscription-edit' );
		$_REQUEST['nonce'] = $_POST['nonce'];

		wp_set_current_user( self::USER_ID );
		$user = wp_get_current_user();
		$user->add_cap( 'manage_woocommerce' );

		// Prevent wp_die() from terminating the test.
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_ajax_wp_die_handler' ] );

		ob_start();
		$this->wcpay_gateway->ajax_get_user_payment_tokens();
		$output = ob_get_clean();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'get_ajax_wp_die_handler' ] );

		$response = json_decode( $output, true );

		$this->assertTrue( $response['success'] );
		$this->assertIsArray( $response['data']['tokens'] );
		$this->assertCount( 0, $response['data']['tokens'] );
	}

	public function test_ajax_get_user_payment_tokens_invalid_user() {
		$_POST['user_id']  = 99999; // Non-existent user.
		$_POST['nonce']    = wp_create_nonce( 'wcpay-subscription-edit' );
		$_REQUEST['nonce'] = $_POST['nonce'];

		wp_set_current_user( self::USER_ID );
		$user = wp_get_current_user();
		$user->add_cap( 'manage_woocommerce' );

		// Prevent wp_die() from terminating the test.
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'get_ajax_wp_die_handler' ] );

		ob_start();
		$this->wcpay_gateway->ajax_get_user_payment_tokens();
		$output = ob_get_clean();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', [ $this, 'get_ajax_wp_die_handler' ] );

		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'Invalid user ID', $response['data']['message'] );
	}

	public function test_remove_single_payment_data_keeps_one_payment_off_subscriptions() {
		$data = [
			'_intent_id'                              => 'pi_previous_attempt',
			'_intention_status'                       => 'requires_action',
			'_charge_id'                              => 'ch_previous_attempt',
			'_wcpay_payment_transaction_id'           => 'txn_previous_attempt',
			'_wcpay_payment_method_details'           => '{"type":"card"}',
			'_wcpay_payment_method_details_charge_id' => 'ch_previous_attempt',
			'_wcpay_transaction_fee'                  => '1.23',
			'_wcpay_transaction_fee_currency'         => 'USD',
			'_wcpay_net'                              => '8.77',
			'_wcpay_card_declined_registry'           => 1700000000,
			'_wc_payment_mode'                        => 'test',
			'_payment_method_id'                      => 'pm_reusable',
			'_stripe_customer_id'                     => 'cus_reusable',
		];

		$this->assertSame(
			[
				'_payment_method_id'  => 'pm_reusable',
				'_stripe_customer_id' => 'cus_reusable',
			],
			$this->wcpay_gateway->remove_single_payment_data( $data )
		);
	}

	public function test_update_renewal_meta_data_excludes_single_payment_meta() {
		$query = $this->wcpay_gateway->update_renewal_meta_data( 'WHERE post_id = 1', null, null );

		$this->assertSame(
			"WHERE post_id = 1 AND `meta_key` NOT IN ('_new_order_tracking_complete', '_intent_id', '_wcpay_completed_intent_id', '_intention_status', '_charge_id', '_wcpay_payment_transaction_id', '_wcpay_payment_method_details', '_wcpay_payment_method_details_charge_id', '_wcpay_transaction_fee', '_wcpay_transaction_fee_currency', '_wcpay_net', '_wcpay_payment_details_removed', '_wcpay_superseded_intent_ids', '_wcpay_superseded_payment_succeeded', '_wcpay_card_declined_registry', '_wc_payment_mode')",
			$query
		);
	}

	/**
	 * A card left attached by an earlier WooPayments attempt isn't copied back onto an order paid with another
	 * gateway, so the takeover cleanup sticks.
	 */
	public function test_subscription_order_tracking_leaves_an_order_paid_with_another_gateway_alone() {
		$order = $this->create_order_with_attached_card( 'cod' );

		$this->wcpay_gateway->maybe_schedule_subscription_order_tracking( $order->get_id(), $order );

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_payment_method_id' ) );
	}

	/**
	 * A WooPayments order still gets its attached card as the payment method, for its subscription's renewals.
	 */
	public function test_subscription_order_tracking_records_the_attached_card_of_a_woopayments_order() {
		$order = $this->create_order_with_attached_card( 'woocommerce_payments' );

		$this->wcpay_gateway->maybe_schedule_subscription_order_tracking( $order->get_id(), $order );

		$this->assertSame( 'pm_mock', wc_get_order( $order->get_id() )->get_meta( '_payment_method_id' ) );
	}

	/**
	 * Creates an order with a WooPayments card attached and no payment method ID recorded.
	 *
	 * @param string $gateway_id The gateway that pays the order.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_attached_card( string $gateway_id ): WC_Order {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->set_payment_method( $gateway_id );
		$order->add_payment_token( WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID ) );
		$order->delete_meta_data( '_payment_method_id' );
		$order->save();
		// The save above may have run the tracking already; start each test from no payment method ID.
		$order->delete_meta_data( '_payment_method_id' );
		$order->save_meta_data();

		return $order;
	}

	public function test_init_hooks_registers_single_payment_meta_filters() {
		foreach ( [ 'wcs_renewal_order_meta_query', 'wcs_subscription_meta_query' ] as $hook ) {
			$this->assertNotNull( WC_Subscriptions::find_gateway_hook_slot( $hook, 'update_renewal_meta_data' ) );
		}

		// The copier declaration belongs to a PHP process with WordPress API files and in-memory options.
		$classes     = [
			WC_Settings_API::class,
			WC_Payment_Gateway::class,
			WC_Payment_Gateway_CC::class,
			WC_Payments_Subscriptions_Utilities::class,
			WC_Payment_Gateway_WCPay_Subscriptions_Trait::class,
			WC_Payment_Gateway_WCPay::class,
			WC_Payments_Features::class,
			WC_Payments_API_Client::class,
			WC_Payments_Account::class,
			WC_Payments_Customer_Service::class,
			Base_Constant::class,
			Intent_Status::class,
			Payment_Method::class,
			WC_Payments_Token_Service::class,
			WC_Payments_Action_Scheduler_Service::class,
			WC_Payments_Order_Service::class,
			Duplicate_Payment_Prevention_Service::class,
			WC_Payments_Localization_Service::class,
			WC_Payments_Fraud_Service::class,
			Duplicates_Detection_Service::class,
			Session_Rate_Limiter::class,
			UPE_Payment_Method::class,
			\WCPay\WooPay\WooPay_Utilities::class,
			WC_Subscriptions::class,
		];
		$class_paths = array_map(
			static function ( string $type ): string {
				return ( new ReflectionClass( $type ) )->getFileName();
			},
			$classes
		);

		$modern = PHPUnit_Utils::run_in_fresh_process(
			<<<'PHP'
			define( 'ABSPATH', $argv[1] );
			define( 'WPINC', 'wp-includes' );
			define( 'WCPAY_PLUGIN_FILE', $argv[2] . '/woocommerce-payments.php' );
			define( 'WP_PLUGIN_DIR', dirname( $argv[2] ) );
			define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
			define( 'WP_PLUGIN_URL', 'https://example.test/wp-content/plugins' );

			foreach ( [ 'compat', 'plugin', 'load', 'functions', 'link-template' ] as $file ) {
				require ABSPATH . WPINC . '/' . $file . '.php';
			}
			require $argv[2] . '/vendor/autoload.php';
			foreach ( array_slice( $argv, 3 ) as $file ) {
				require_once $file;
			}

			class WC_Subscriptions_Data_Copier {}

			$wp_plugin_paths = [];
			$options = [
				'woocommerce_woocommerce_payments_settings' => [ 'enabled' => 'yes', 'saved_cards' => 'yes' ],
				'wcpay_check_subscriptions_eligibility_after_onboarding' => '0',
				'_wcpay_feature_subscriptions'   => '1',
				'_wcpay_feature_stripe_billing'  => '0',
			];
			foreach ( $options as $option => $value ) {
				add_filter( 'pre_option_' . $option, static function () use ( $value ) {
					return $value;
				} );
			}

			// Registration needs typed collaborators. The metadata callbacks do not use their state.
			$dependency = static function ( string $class ) {
				return ( new ReflectionClass( $class ) )->newInstanceWithoutConstructor();
			};
			$token_service = $dependency( WC_Payments_Token_Service::class );
			$card = new \WCPay\Payment_Methods\UPE_Payment_Method( $token_service, \WCPay\PaymentMethods\Configs\Definitions\CardDefinition::class );
			$gateway = new WC_Payment_Gateway_WCPay(
				$dependency( WC_Payments_API_Client::class ),
				$dependency( WC_Payments_Account::class ),
				$dependency( WC_Payments_Customer_Service::class ),
				$token_service,
				$dependency( WC_Payments_Action_Scheduler_Service::class ),
				$card,
				[ 'card' => $card ],
				$dependency( WC_Payments_Order_Service::class ),
				$dependency( \WCPay\Duplicate_Payment_Prevention_Service::class ),
				$dependency( WC_Payments_Localization_Service::class ),
				$dependency( WC_Payments_Fraud_Service::class ),
				$dependency( \WCPay\Duplicates_Detection_Service::class )
			);
			$gateway->init_hooks();

			$data = [
				'_new_order_tracking_complete' => 'yes',
				'_intent_id'                   => 'pi_old_payment',
				'_payment_method_id'           => 'pm_reusable',
			];
			$renewal_hook = 'wc_subscriptions_renewal_order_data';
			$object_hook = 'wc_subscriptions_object_data';

			echo json_encode( [
				$gateway->supports( 'subscriptions' ),
				has_action( 'init', [ $gateway, 'maybe_update_properties_with_country' ] ),
				has_filter( $renewal_hook, [ $gateway, 'remove_data_renewal_order' ] ),
				has_filter( $object_hook, [ $gateway, 'remove_single_payment_data' ] ),
				apply_filters( $renewal_hook, $data, null, null ),
				apply_filters( $object_hook, $data ),
			], JSON_THROW_ON_ERROR );
			PHP,
			ABSPATH,
			dirname( __DIR__, 2 ),
			...$class_paths
		);

		$this->assertSame(
			[
				true,
				10,
				10,
				10,
				[
					'_intent_id'         => 'pi_old_payment',
					'_payment_method_id' => 'pm_reusable',
				],
				[
					'_new_order_tracking_complete' => 'yes',
					'_payment_method_id'           => 'pm_reusable',
				],
			],
			json_decode( $modern, true, 512, JSON_THROW_ON_ERROR )
		);
	}

	private function mock_wcs_get_subscriptions_for_order( $subscriptions ) {
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function ( $_unused_order ) use ( $subscriptions ) {
				return $subscriptions;
			}
		);
	}

	private function mock_wcs_is_subscription( $return_value ) {
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) use ( $return_value ) {
				return $return_value;
			}
		);
	}

	/**
	 * Save a WooCommerce order for cases that only read totals or payment metadata.
	 */
	private function create_order_without_items(): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( self::USER_ID );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '50' );
		$order->save();
		return $order;
	}

	/**
	 * Creates a saved-card renewal whose subscription has a missing Stripe customer.
	 *
	 * @return array The renewal order and its subscription.
	 */
	private function create_renewal_with_stale_customer() {
		$token         = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );
		$renewal_order = WC_Helper_Order::create_order( self::USER_ID );
		$renewal_order->add_payment_token( $token );
		$this->order_service->set_customer_id_for_order( $renewal_order, 'cus_stale' );

		$subscription = new WC_Subscription();
		$subscription->add_payment_token( $token );
		$subscription->update_meta_data( '_stripe_customer_id', 'cus_stale' );
		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => $subscription ] );

		return [ $renewal_order, $subscription ];
	}

	private function mock_wcs_get_subscriptions_for_renewal_order( $value ) {
		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			function ( $_unused_order ) use ( $value ) {
				return $value;
			}
		);
	}

	/**
	 * Runs a scheduled renewal whose payment processing throws $exception, and returns the latest
	 * order note content. Used to exercise the unusable-saved-payment-method detection. TRAPLAT-3995.
	 *
	 * @param API_Exception $exception The exception thrown while processing the renewal payment.
	 * @return string The content of the latest order note on the renewal order.
	 */
	private function get_failed_renewal_note_for_exception( API_Exception $exception ): string {
		$renewal_order = $this->create_order_without_items();
		$token         = WC_Helper_Token::create_token( 'new_payment_method', self::USER_ID );
		$renewal_order->add_payment_token( $token );

		$this->mock_wcs_get_subscriptions_for_renewal_order( [ '1' => new WC_Subscription() ] );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willThrowException( $exception );

		$this->wcpay_gateway->scheduled_subscription_payment( $renewal_order->get_total(), $renewal_order );

		$this->assertEquals( 'failed', $renewal_order->get_status() );

		$notes = wc_get_order_notes(
			[
				'order_id' => $renewal_order->get_id(),
				'limit'    => 1,
			]
		);

		return $notes[0]->content;
	}

	public function test_process_payment_refuses_a_subscription_outside_the_change_payment_method_flow() {
		// A subscription paid without change_payment_method is refused.
		$_GET  = [];
		$token = WC_Helper_Token::create_token( 'pm_mock', self::USER_ID );

		$subscription = WC_Helper_Order::create_order( self::USER_ID );
		$_POST        = [
			'payment_method' => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token' => $token->get_id(),
		];

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $subscription ) {
				return $order instanceof WC_Order && $order->get_id() === $subscription->get_id();
			}
		);

		// No PaymentIntent is ever created: the subscription is refused before any server request.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->wcpay_gateway->process_payment( $subscription->get_id() );

		$this->assertSame( 'fail', $result['result'] );
		// Left untouched (not charged, completed, or moved to failed).
		$this->assertSame( 'pending', wc_get_order( $subscription->get_id() )->get_status() );

		WC_Subscriptions::set_wcs_is_subscription( null );
	}

	/**
	 * A renewal or resubscribe checked out in another currency than its subscription is refused before any request
	 * to the server, and the order keeps its status.
	 *
	 * @dataProvider provider_orders_rebuilt_from_a_subscription
	 *
	 * @param string $relation How the order relates to the subscription.
	 */
	public function test_process_payment_refuses_an_order_in_another_currency_than_its_subscription( string $relation ) {
		$order        = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR );
		$subscription = new WC_Subscription();
		$subscription->set_currency( Currency_Code::POUND_STERLING );
		WC_Subscriptions::mock_related_subscription( $order, $relation, $subscription );
		WC_Subscriptions::set_wcs_is_subscription( '__return_false' );
		wc_clear_notices();

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( 'This order uses a different currency from your subscription. Please contact the store for help completing your payment.', wc_get_notices( 'error' )[0]['notice'] );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertContains( 'WooPayments did not process this payment: the order is in USD, but its subscription is in GBP.', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}

	/**
	 * Orders whose cart is rebuilt from a subscription's amounts.
	 *
	 * @return array
	 */
	public function provider_orders_rebuilt_from_a_subscription(): array {
		return [
			'renewal, early renewal included' => [ 'renewal' ],
			'resubscribe'                     => [ 'resubscribe' ],
		];
	}

	/**
	 * WooPay's preflight check places the order before Subscriptions links an early renewal or a resubscribe to its
	 * subscription, so the cart item is what names the subscription.
	 *
	 * @dataProvider provider_cart_items_rebuilt_from_a_subscription
	 *
	 * @param string $set_cart_contains The WC_Subscriptions setter that stubs the cart lookup.
	 * @param string $cart_item_key     The cart item key that holds the subscription ID.
	 */
	public function test_process_payment_refuses_a_cart_item_in_another_currency_during_the_woopay_preflight_check( string $set_cart_contains, string $cart_item_key ) {
		$order        = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR );
		$subscription = new WC_Subscription();
		$subscription->set_currency( Currency_Code::POUND_STERLING );
		WC_Subscriptions::set_wcs_is_subscription( '__return_false' );
		WC_Subscriptions::$set_cart_contains(
			function () use ( $cart_item_key ) {
				return [ $cart_item_key => [ 'subscription_id' => self::SUBSCRIPTION_ID ] ];
			}
		);
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $subscription_id ) use ( $subscription ) {
				return self::SUBSCRIPTION_ID === $subscription_id ? $subscription : false;
			}
		);
		$this->simulate_request_signed_by_woopay();
		$_POST['is-woopay-preflight-check'] = true;
		wc_clear_notices();

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( 'This order uses a different currency from your subscription. Please contact the store for help completing your payment.', wc_get_notices( 'error' )[0]['notice'] );
	}

	/**
	 * Cart items that Subscriptions rebuilds from a subscription's amounts.
	 *
	 * @return array
	 */
	public function provider_cart_items_rebuilt_from_a_subscription(): array {
		return [
			'renewal, early renewal included' => [ 'wcs_cart_contains_renewal', 'subscription_renewal' ],
			'resubscribe'                     => [ 'wcs_cart_contains_resubscribe', 'subscription_resubscribe' ],
		];
	}

	/**
	 * Stands in for a request WooPay signed, on a store the platform keeps on the signed path.
	 */
	private function simulate_request_signed_by_woopay(): void {
		$cache = $this->createMock( WCPay\Database_Cache::class );
		$cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => true ] );

		WC_Payments::set_database_cache( $cache );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	/**
	 * Creates an order in the given currency.
	 *
	 * @param string $currency Currency code.
	 *
	 * @return WC_Order
	 */
	private function create_order_in( string $currency ): WC_Order {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->set_currency( $currency );
		$order->save();

		return $order;
	}
}
