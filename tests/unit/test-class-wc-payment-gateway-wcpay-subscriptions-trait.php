<?php
/**
 * Class WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;

/**
 * WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test unit tests.
 */
class WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test extends WCPAY_UnitTestCase {

	/**
	 * Billing address for the renewal, distinct from the customer's account address.
	 */
	private const RENEWAL_BILLING_EMAIL = 'renewal-buyer@example.org';

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay_Subscriptions_Trait|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_wcpay_subscriptions_trait;

	public function set_up() {
		parent::set_up();

		$this->mock_wcpay_subscriptions_trait = $this->getMockForTrait(
			WC_Payment_Gateway_WCPay_Subscriptions_Trait::class,
			[],
			'',
			true,
			true,
			true,
			[
				'is_subscriptions_enabled',
				'is_subscriptions_plugin_active',
			]
		);

		$this->mock_wcpay_subscriptions_trait->supports = [];
		$this->mock_wcpay_subscriptions_trait->id       = 'woocommerce_payments';
	}

	public function test_maybe_init_subscriptions_with_subscriptions_disabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( false );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );
	}

	public function test_maybe_init_subscriptions_with_wcs_enabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_plugin_active' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [
			'multiple_subscriptions',
			'subscription_cancellation',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change',
			'subscription_reactivation',
			'subscription_suspension',
			'subscriptions',
			'subscription_amount_changes',
			'subscription_date_changes',
		];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );
	}

	public function test_maybe_init_subscriptions_with_stripe_billing_enabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_plugin_active' )
			->willReturn( false );

		update_option( '_wcpay_feature_stripe_billing', '1' );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [
			'multiple_subscriptions',
			'subscription_cancellation',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change',
			'subscription_reactivation',
			'subscription_suspension',
			'subscriptions',
			'gateway_scheduled_payments',
		];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );

		delete_option( '_wcpay_feature_stripe_billing' );
	}

	public function test_maybe_update_subscription_payment_method_updates_single_subscription() {
		$order = new WC_Order();
		$order->set_payment_method( 'bacs' );

		$payment_token = new WC_Payment_Token_CC();
		$payment_token->set_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->mock_wcpay_subscriptions_trait
			->method( 'get_payment_token' )
			->with( $order )
			->willReturn( $payment_token );

		WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls = [];
		WC_Subscriptions_Change_Payment_Gateway::$update_all_calls            = [];
		WC_Subscriptions_Change_Payment_Gateway::$will_update_all_return      = false;

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$this->mock_wcpay_subscriptions_trait->maybe_update_subscription_payment_method( $order );

			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls
			);
			$this->assertSame( [], WC_Subscriptions_Change_Payment_Gateway::$update_all_calls );
			$this->assertSame( [ 'Payment method updated.' ], array_column( wc_get_notices( 'success' ), 'notice' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	public function test_maybe_update_subscription_payment_method_updates_all_subscriptions() {
		$order = new WC_Order();
		$order->set_payment_method( 'bacs' );

		$payment_token = new WC_Payment_Token_WCPay_Amazon_Pay();
		$payment_token->set_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id() );

		$this->mock_wcpay_subscriptions_trait
			->method( 'get_payment_token' )
			->with( $order )
			->willReturn( $payment_token );

		WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls = [];
		WC_Subscriptions_Change_Payment_Gateway::$update_all_calls            = [];
		WC_Subscriptions_Change_Payment_Gateway::$will_update_all_return      = true;
		WC_Subscriptions_Change_Payment_Gateway::$update_all_return           = true;

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$this->mock_wcpay_subscriptions_trait->maybe_update_subscription_payment_method( $order );

			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments_amazon_pay',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls
			);
			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments_amazon_pay',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_all_calls
			);
			$this->assertSame( [ 'Payment method updated for all your current subscriptions.' ], array_column( wc_get_notices( 'success' ), 'notice' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	public function test_amazon_pay_subscription_hooks_charge_the_renewal_and_update_the_subscription() {
		$amazon_pay_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id();
		$customer_id           = self::factory()->user->create( [ 'role' => 'customer' ] );
		$token                 = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_renewal', $customer_id );

		$renewal_order = new WC_Order();
		$renewal_order->set_customer_id( $customer_id );
		$renewal_order->set_billing_email( self::RENEWAL_BILLING_EMAIL );
		$renewal_order->set_payment_method( $amazon_pay_gateway_id );
		$renewal_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$renewal_order->set_total( '12.34' );
		$renewal_order->save();
		$renewal_order->add_payment_token( $token );
		WC_Payments::get_order_service()->set_customer_id_for_order( $renewal_order, 'cus_amazon_renewal' );

		$subscription = new WC_Order();
		$subscription->set_customer_id( $customer_id );
		$subscription->set_payment_method( $amazon_pay_gateway_id );
		$subscription->save();
		WC_Payments::get_order_service()->set_customer_id_for_order( $subscription, 'cus_previous_amazon' );

		$previous_token = WC_Helper_Token::create_amazon_pay_token( 'pm_previous_amazon', $customer_id );
		$subscription->add_payment_token( $previous_token );
		$sibling = new WC_Order();
		$sibling->set_customer_id( $customer_id );
		$sibling->set_payment_method( $amazon_pay_gateway_id );
		$sibling->save();
		$sibling->add_payment_token( $previous_token );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )->method( 'set_amount' )->with( 1234 )->willReturn( $request );
		$request->expects( $this->once() )->method( 'set_currency_code' )->with( 'usd' )->willReturn( $request );
		$request->expects( $this->once() )->method( 'set_payment_method' )->with( 'pm_amazon_renewal' );
		$request->expects( $this->once() )->method( 'set_customer' )->with( 'cus_amazon_renewal' );
		$request->expects( $this->once() )->method( 'set_off_session' )->with( true );
		$request->expects( $this->once() )->method( 'format_response' )->willReturn(
			WC_Helper_Intention::create_intention(
				[
					'id'                   => 'pi_amazon_renewal',
					'amount'               => 1234,
					'status'               => Intent_Status::REQUIRES_ACTION,
					'customer_id'          => 'cus_amazon_renewal',
					'payment_method_id'    => 'pm_amazon_renewal',
					'payment_method_types' => [ Payment_Method::AMAZON_PAY ],
				],
				false
			)
		);

		$emails         = WC()->mailer()->get_emails();
		$recovery_email = $emails['WC_Payments_Email_Failed_Renewal_Authentication'] ?? null;
		// WordPress restores hooks between tests, while older WooCommerce versions retain the initialized mailer.
		if ( $recovery_email && false === has_action( 'woocommerce_woocommerce_payments_payment_requires_action', [ $recovery_email, 'trigger' ] ) ) {
			/** This filter is documented in WooCommerce's WC_Emails::init(). */
			$emails         = apply_filters( 'woocommerce_email_classes', $emails );
			$recovery_email = $emails['WC_Payments_Email_Failed_Renewal_Authentication'] ?? null;
		}
		$this->assertInstanceOf( WC_Payments_Email_Failed_Renewal_Authentication::class, $recovery_email );
		$messages = $this->capture_renewal_recovery_mail( $amazon_pay_gateway_id, $renewal_order, $recovery_email );

		$saved_renewal = new WC_Order( $renewal_order->get_id() );
		$this->assertSame( 'pi_amazon_renewal', WC_Payments::get_order_service()->get_intent_id_for_order( $saved_renewal ) );
		$this->assertSame( 'failed', $saved_renewal->get_status() );
		$this->assertTrue( $saved_renewal->needs_payment() );
		$this->assertCount( 1, $messages, 'The renewal must send one customer recovery email.' );
		$this->assertSame( [ 'renewal-buyer@example.org' ], (array) $messages[0]['to'] );
		$this->assert_email_links_to_payable_renewal( $messages[0]['message'], $saved_renewal );

		do_action( 'woocommerce_subscription_failing_payment_method_updated_' . $amazon_pay_gateway_id, $subscription, $saved_renewal ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$saved_subscription = new WC_Order( $subscription->get_id() );
		$this->assertSame( [ $previous_token->get_id(), $token->get_id() ], array_map( 'intval', $saved_subscription->get_payment_tokens() ) );
		$saved_sibling = new WC_Order( $sibling->get_id() );
		$this->assertSame( [ $previous_token->get_id() ], array_map( 'intval', $saved_sibling->get_payment_tokens() ) );
		$this->assertSame( 'cus_amazon_renewal', WC_Payments::get_order_service()->get_customer_id_for_order( $saved_subscription ) );
	}

	/**
	 * Runs the scheduled renewal and captures its registered recovery email at the WordPress mail boundary.
	 *
	 * @param string                                         $gateway_id Gateway attached to the renewal.
	 * @param WC_Order                                       $renewal_order Scheduled renewal order.
	 * @param WC_Payments_Email_Failed_Renewal_Authentication $recovery_email Registered customer email.
	 * @return array[]
	 */
	private function capture_renewal_recovery_mail( string $gateway_id, WC_Order $renewal_order, WC_Payments_Email_Failed_Renewal_Authentication $recovery_email ): array {
		global $wp_filter;

		$email_state = get_object_vars( $recovery_email );

		// The recovery email can disconnect the original invoice and install retry filters.
		$original_hooks = [];
		foreach ( [
			'woocommerce_generated_manual_renewal_order_renewal_notification',
			'woocommerce_order_status_failed_renewal_notification',
			'wcs_get_retry_rule_raw',
			'wp_mail_from',
			'wp_mail_from_name',
			'wp_mail_content_type',
		] as $hook ) {
			$original_hooks[ $hook ] = isset( $wp_filter[ $hook ] ) ? clone $wp_filter[ $hook ] : null;
		}

		$original_renewal_check = WC_Subscriptions::$wcs_order_contains_renewal;
		$renewal_id             = $renewal_order->get_id();
		WC_Subscriptions::wcs_order_contains_renewal( static fn( $order_id ) => $renewal_id === $order_id );

		$messages    = [];
		$is_recovery = false;
		// A failed order may also send native WooCommerce emails. Match the registered customer email at send time.
		$identify = static function ( $params, $email ) use ( $recovery_email, &$is_recovery ) {
			$is_recovery = $recovery_email === $email;
			return $params;
		};
		$capture  = static function ( $result, $mail ) use ( &$messages, &$is_recovery ) {
			if ( ! $is_recovery ) {
				return $result;
			}

			$messages[]  = $mail;
			$is_recovery = false;
			return true;
		};
		add_filter( 'woocommerce_mail_callback_params', $identify, 10, 2 );
		add_filter( 'pre_wp_mail', $capture, 10, 2 );

		try {
			do_action( 'woocommerce_scheduled_subscription_payment_' . $gateway_id, $renewal_order->get_total(), $renewal_order ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		} finally {
			remove_filter( 'pre_wp_mail', $capture, 10 );
			remove_filter( 'woocommerce_mail_callback_params', $identify, 10 );
			WC_Subscriptions::wcs_order_contains_renewal( $original_renewal_check );
			foreach ( $email_state as $property => $value ) {
				$recovery_email->$property = $value;
			}
			foreach ( $original_hooks as $hook => $original ) {
				if ( null === $original ) {
					unset( $wp_filter[ $hook ] );
				} else {
					$wp_filter[ $hook ] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
		}

		return $messages;
	}

	/**
	 * Checks the destination and payment parameters of a clickable link in the message.
	 *
	 * @param string   $message Rendered HTML.
	 * @param WC_Order $renewal_order Persisted renewal awaiting payment.
	 */
	private function assert_email_links_to_payable_renewal( string $message, WC_Order $renewal_order ): void {
		$endpoint_url   = wc_get_endpoint_url( 'order-pay', (string) $renewal_order->get_id(), wc_get_checkout_url() );
		$endpoint       = wp_parse_url( $endpoint_url );
		$expected_query = [];
		wp_parse_str( $endpoint['query'] ?? '', $expected_query );
		$expected_query['key']           = $renewal_order->get_order_key();
		$expected_query['pay_for_order'] = 'true';
		ksort( $expected_query );
		unset( $endpoint['query'], $endpoint['fragment'] );

		$document = new DOMDocument();
		$document->loadHTML( $message, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

		$xpath = new DOMXPath( $document );
		// Treat nonbreaking spaces as whitespace in text and image labels.
		$content_query = "normalize-space(translate(., '\u{00a0}', ' '))"
			. " or .//img[normalize-space(@src) and normalize-space(translate(@alt, '\u{00a0}', ' '))]";
		$links         = [];
		foreach ( $document->getElementsByTagName( 'a' ) as $link ) {
			if ( ! $xpath->evaluate( $content_query, $link ) ) {
				continue;
			}

			$destination = wp_parse_url( $link->getAttribute( 'href' ) );
			if ( ! is_array( $destination ) ) {
				continue;
			}

			$query = [];
			wp_parse_str( $destination['query'] ?? '', $query );
			unset( $destination['query'], $destination['fragment'] );
			$payment_query = array_intersect_key( $query, $expected_query );
			ksort( $payment_query );
			$links[] = [ $destination, $payment_query ];
		}

		$this->assertContains(
			[ $endpoint, $expected_query ],
			$links,
			'The recovery email must contain a labeled link to the renewal order with its key and pay_for_order flag.'
		);
	}

	public function test_is_changing_payment_method_for_subscription_is_true_for_a_subscription_object() {
		// With no change_payment_method in the query string, the decision must come from the object.
		unset( $_GET['change_payment_method'] );

		$subscription = new WC_Subscription();
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $subscription ) {
				return $order === $subscription;
			}
		);

		// A subscription handed to the gateway is always a payment method change.
		$this->assertTrue( $this->mock_wcpay_subscriptions_trait->is_changing_payment_method_for_subscription( $subscription ) );
		// With no order and no query arg, nothing marks it as a change-payment request.
		$this->assertFalse( $this->mock_wcpay_subscriptions_trait->is_changing_payment_method_for_subscription() );

		WC_Subscriptions::set_wcs_is_subscription( null );
	}

	/**
	 * An old "change payment method" link opened on a store with no subscriptions engine must not end in a fatal
	 * error. The suite defines `wcs_is_subscription()`, so this runs in a process without it.
	 */
	public function test_is_changing_payment_method_for_subscription_is_false_without_a_subscriptions_engine() {
		$output = PHPUnit_Utils::run_in_fresh_process(
			<<<'PHP'
			define( 'ABSPATH', $argv[1] );
			define( 'WPINC', 'wp-includes' );
			// WooCommerce's formatting functions add filters when loaded.
			require ABSPATH . WPINC . '/plugin.php';
			foreach ( array_slice( $argv, 2 ) as $file ) {
				require_once $file;
			}

			$checker = new class() {
				use WC_Payments_Subscriptions_Utilities;
			};
			$_GET['change_payment_method'] = '123';
			echo json_encode( [ $checker->is_changing_payment_method_for_subscription(), $checker->is_changing_payment_method_for_subscription( 123 ) ] );
			PHP,
			ABSPATH,
			( new ReflectionFunction( 'wp_unslash' ) )->getFileName(),
			( new ReflectionFunction( 'wc_clean' ) )->getFileName(),
			( new ReflectionClass( WC_Payments_Subscriptions_Utilities::class ) )->getFileName()
		);

		$this->assertSame( [ false, false ], json_decode( $output, true ) );
	}

	/**
	 * WooPayments no longer bundles the subscriptions library, and only WooCommerce Subscriptions loads it now.
	 */
	public function test_get_subscriptions_core_version_is_null_without_the_subscriptions_library() {
		$utilities = new class() {
			use WC_Payments_Subscriptions_Utilities;
		};

		$this->assertNull( $utilities->get_subscriptions_core_version() );
	}
}
