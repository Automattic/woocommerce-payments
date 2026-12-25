<?php
/**
 * Trait WC_Payment_Gateway_WCPay_Subscriptions_Trait
 *
 * @package WooCommerce\Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\API_Merchant_Exception;
use WCPay\Exceptions\Invalid_Payment_Method_Exception;
use WCPay\Exceptions\Add_Payment_Method_Exception;
use WCPay\Exceptions\Order_Not_Found_Exception;
use WCPay\Logger;
use WCPay\Payment_Information;
use WCPay\Session_Rate_Limiter;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Payment_Type;
use WCPay\Constants\Payment_Initiated_By;
use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\LinkDefinition;

/**
 * Gateway class for WooPayments, with added compatibility with WooCommerce Subscriptions.
 */
trait WC_Payment_Gateway_WCPay_Subscriptions_Trait {

	use WC_Payments_Subscriptions_Utilities;

	/**
	 * Retrieve payment token from a subscription or order.
	 *
	 * @param WC_Order $order Order or subscription object.
	 *
	 * @return null|WC_Payment_Token Last token associated with order or subscription.
	 */
	abstract protected function get_payment_token( $order );

	/**
	 * Process the payment for a given order.
	 *
	 * @param WC_Cart|null              $cart Cart.
	 * @param WCPay\Payment_Information $payment_information Payment info.
	 * @param bool                      $scheduled_subscription_payment Used to determinate is scheduled subscription payment to add more fields into API request.
	 *
	 * @return array|null                   An array with result of payment and redirect URL, or nothing.
	 * @throws API_Exception                Error processing the payment.
	 * @throws Add_Payment_Method_Exception When $0 order processing failed.
	 */
	abstract public function process_payment_for_order( $cart, $payment_information, $scheduled_subscription_payment = false );


	/**
	 * Get the payment method to use for the intent.
	 *
	 * @return string The payment method to use for the intent (e.g. 'card')
	 */
	abstract public function get_payment_method_to_use_for_intent();

	/**
	 * Saves the payment token to the order.
	 *
	 * @param WC_Order         $order The order.
	 * @param WC_Payment_Token $token The token to save.
	 */
	abstract public function add_token_to_order( $order, $token );

	/**
	 * Ensures a payment method is saved as a WooCommerce token and attached to the order/subscription.
	 *
	 * @param WC_Order     $order             The order.
	 * @param string       $payment_method_id The payment method ID.
	 * @param WP_User|null $user              The user to attach the token to.
	 * @return WC_Payment_Token The saved token.
	 *
	 * @throws Exception When the payment method cannot be saved for the order customer.
	 */
	abstract public function ensure_payment_method_token_for_order( $order, $payment_method_id, $user = null );

	/**
	 * Returns a formatted token list for a user.
	 *
	 * @param int         $user_id    The user ID.
	 * @param string|null $gateway_id Optional gateway ID to filter tokens. Defaults to card gateway.
	 */
	abstract protected function get_user_formatted_tokens_array( $user_id, $gateway_id = null );

	/**
	 * Prepares the payment information object.
	 *
	 * @param WC_Order $order The order whose payment will be processed.
	 * @return Payment_Information An object, which describes the payment.
	 */
	abstract protected function prepare_payment_information( $order );

	/**
	 * Stores the payment method meta table name
	 *
	 * @var string
	 */
	private static $payment_method_meta_table = 'wc_order_tokens';

	/**
	 * Stores the payment method meta key name
	 *
	 * @var string
	 */
	private static $payment_method_meta_key = 'token';

	/**
	 * Stores a flag to indicate if the subscription integration hooks have been attached.
	 *
	 * The callbacks attached as part of maybe_init_subscriptions() only need to be attached once to avoid duplication.
	 *
	 * @var bool False by default, true once the callbacks have been attached.
	 */
	private static $has_attached_integration_hooks = false;

	/**
	 * Get the list of WCPay gateway IDs that support reusable payment methods for subscriptions.
	 * These gateways can be charged for recurring payments.
	 *
	 * @return array List of reusable gateway IDs.
	 */
	private function get_reusable_wcpay_gateway_ids() {
		return [
			WC_Payment_Gateway_WCPay::GATEWAY_ID, // Card gateway.
			WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id(),
		];
	}

	/**
	 * Check if a gateway ID is a reusable WCPay gateway that supports subscription renewals.
	 *
	 * @param string $gateway_id The gateway ID to check.
	 * @return bool True if the gateway is reusable.
	 */
	private function is_reusable_wcpay_gateway( $gateway_id ) {
		return in_array( $gateway_id, $this->get_reusable_wcpay_gateway_ids(), true );
	}

	/**
	 * Get a descriptive payment method title from a token.
	 *
	 * For credit cards, returns "{title} ending in {last4}".
	 * For Amazon Pay, returns "{title} ({redacted_email})".
	 * For Link, returns "{title} ({redacted_email})".
	 * For other tokens, returns the default title.
	 *
	 * @param WC_Payment_Token|null $token   The payment token.
	 * @param string                $default_title The default title to return if token cannot be processed.
	 * @return string The payment method title with identifying details.
	 */
	private function get_payment_method_title_from_token( $token, $default_title ) {
		if ( ! $token ) {
			return $default_title;
		}

		if ( $token instanceof WC_Payment_Token_CC ) {
			$last4 = $token->get_last4();
			// Avoid duplication if the title already contains the last4.
			if ( ! empty( $last4 ) && false === strpos( $default_title, $last4 ) ) {
				// Use the specific card brand (e.g. "Visa") when available instead of $default_title,
				// which may refer to a different payment method type (e.g. "Link" from a previous subscription payment).
				$card_type = $token->get_card_type();
				$title     = ! empty( $card_type ) ? wc_get_credit_card_type_label( $card_type ) : $default_title;
				// translators: 1: payment method likely credit card, 2: last 4 digit.
				return sprintf( __( '%1$s ending in %2$s', 'woocommerce-payments' ), $title, $last4 );
			}
		}

		if ( $token instanceof WC_Payment_Token_WCPay_Amazon_Pay ) {
			$email = $token->get_email();
			// Avoid duplication if the title already contains the email.
			if ( ! empty( $email ) && false === strpos( $default_title, $email ) ) {
				// translators: 1: payment method (Amazon Pay), 2: redacted customer email.
				return sprintf( __( '%1$s (%2$s)', 'woocommerce-payments' ), $default_title, $email );
			}
		}

		if ( $token instanceof WC_Payment_Token_WCPay_Link ) {
			$email = $token->get_redacted_email();
			// Avoid duplication if the title already contains the email.
			if ( ! empty( $email ) && false === strpos( $default_title, $email ) ) {
				// Link uses the card gateway, so $default_title is "Card". Use the Link brand name instead,
				// which is country-aware ("Onelink" for GB, "Link" elsewhere).
				// translators: 1: payment method (Link or Onelink), 2: redacted customer email.
				return sprintf( __( '%1$s (%2$s)', 'woocommerce-payments' ), LinkDefinition::get_title( $this->get_account_country() ), $email );
			}
		}

		return $default_title;
	}

	/**
	 * Check if a subscription or order belongs to this specific gateway or a related WCPay gateway
	 * that this gateway should handle (e.g., card gateway handling Amazon Pay display).
	 *
	 * @param WC_Order|WC_Subscription $order The order or subscription to check.
	 * @return bool True if this gateway should handle the order.
	 */
	private function should_handle_order( $order ) {
		$payment_method = $order->get_payment_method();

		// Direct match - order uses this gateway.
		if ( $payment_method === $this->id ) {
			return true;
		}

		// Subscriptions' hooks are only registered to the base card gateway.
		// The main gateway should be used for all reusable payment methods.
		if ( in_array( $payment_method, $this->get_reusable_wcpay_gateway_ids(), true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Initialize subscription support and hooks.
	 */
	public function maybe_init_subscriptions() {
		if ( ! $this->is_subscriptions_enabled() ) {
			return;
		}

		/*
		 * Base set of subscription features to add.
		 * The WCPay payment gateway supports these features
		 * for both WCPay Subscriptions and WooCommerce Subscriptions.
		 */
		$payment_gateway_features = [
			'multiple_subscriptions',
			'subscription_cancellation',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change',
			'subscription_reactivation',
			'subscription_suspension',
			'subscriptions',
		];

		if ( ! WC_Payments_Features::should_use_stripe_billing() ) {
			/*
			 * Subscription amount & date changes are only supported
			 * when Stripe Billing is not in use.
			 */
			$payment_gateway_features = array_merge(
				$payment_gateway_features,
				[
					'subscription_amount_changes',
					'subscription_date_changes',
				]
			);
		} else {
			/*
			 * The gateway_scheduled_payments feature is only supported
			 * for WCPay Subscriptions.
			 */
			$payment_gateway_features[] = 'gateway_scheduled_payments';
		}

		$this->supports = array_merge( $this->supports, $payment_gateway_features );
	}

	/**
	 * Initializes this trait's WP hooks.
	 *
	 * Generic hooks are registered once by the base gateway.
	 * Gateway-specific hooks (for renewals) are registered by each reusable gateway.
	 * Non-reusable gateways (iDEAL, Bancontact, etc.) do not register subscription hooks.
	 *
	 * @return void
	 */
	public function maybe_init_subscriptions_hooks() {
		if ( ! $this->is_subscriptions_enabled() ) {
			return;
		}

		if ( self::$has_attached_integration_hooks ) {
			return;
		}

		// Only the base gateway registers hooks to avoid duplication.
		if ( WC_Payment_Gateway_WCPay::GATEWAY_ID !== $this->id ) {
			return;
		}

		self::$has_attached_integration_hooks = true;

		add_filter( 'woocommerce_email_classes', [ $this, 'add_emails' ], 20 );

		add_action( 'woocommerce_checkout_subscription_created', [ $this, 'maybe_force_subscription_to_manual' ], 10, 1 );

		// Register gateway-specific hooks for all reusable gateways.
		foreach ( $this->get_reusable_wcpay_gateway_ids() as $gateway_id ) {
			add_action( 'woocommerce_scheduled_subscription_payment_' . $gateway_id, [ $this, 'scheduled_subscription_payment' ], 10, 2 );
			add_action( 'woocommerce_subscription_failing_payment_method_updated_' . $gateway_id, [ $this, 'update_failing_payment_method' ], 10, 2 );
		}

		add_filter( 'wc_payments_display_save_payment_method_checkbox', [ $this, 'display_save_payment_method_checkbox' ], 10 );

		// Display the payment method used for a subscription in the "My Subscriptions" table.
		add_filter( 'woocommerce_my_subscriptions_payment_method', [ $this, 'maybe_render_subscription_payment_method' ], 10, 2 );

		// Override the payment method display for Link subscriptions in all contexts (admin + customer).
		// The gateway title is "Card" for Link subscriptions because Link uses the card gateway.
		add_filter( 'woocommerce_subscription_payment_method_to_display', [ $this, 'maybe_override_link_subscription_payment_method_display' ], 10, 2 );

		// Hide "Change payment" button for manual subscriptions with non-reusable payment methods.
		add_filter( 'wcs_view_subscription_actions', [ $this, 'maybe_hide_change_payment_for_manual_subscriptions' ], 10, 2 );

		// Hide "Auto-renew" toggle for manual subscriptions with non-reusable payment methods.
		add_filter( 'user_has_cap', [ $this, 'maybe_hide_auto_renew_toggle_for_manual_subscriptions' ], 100, 3 );

		// Used to filter out unwanted metadata on new renewal orders.
		if ( ! class_exists( 'WC_Subscriptions_Data_Copier' ) ) {
			add_filter( 'wcs_renewal_order_meta_query', [ $this, 'update_renewal_meta_data' ], 10, 3 );
			add_filter( 'wcs_subscription_meta_query', [ $this, 'update_renewal_meta_data' ], 10, 3 );
		} else {
			add_filter( 'wc_subscriptions_renewal_order_data', [ $this, 'remove_data_renewal_order' ], 10, 3 );
			add_filter( 'wc_subscriptions_object_data', [ $this, 'remove_single_payment_data' ] );
		}

		// Allow store managers to manually set Stripe as the payment method on a subscription.
		add_filter( 'woocommerce_subscription_payment_meta', [ $this, 'add_subscription_payment_meta' ], 10, 2 );
		add_filter( 'woocommerce_subscription_validate_payment_meta', [ $this, 'validate_subscription_payment_meta' ], 10, 3 );
		add_action( 'wcs_save_other_payment_meta', [ $this, 'save_meta_in_order_tokens' ], 10, 4 );

		// To make sure payment meta is copied from subscription to order.
		add_filter( 'wcs_copy_payment_meta_to_order', [ $this, 'append_payment_meta' ], 10, 3 );

		add_filter( 'woocommerce_subscription_note_old_payment_method_title', [ $this, 'get_specific_old_payment_method_title' ], 10, 3 );
		add_filter( 'woocommerce_subscription_note_new_payment_method_title', [ $this, 'get_specific_new_payment_method_title' ], 10, 3 );

		add_action( 'woocommerce_admin_order_data_after_billing_address', [ $this, 'add_payment_method_select_to_subscription_edit' ] );

		// Update subscriptions token when user sets a default payment method.
		add_filter( 'woocommerce_subscriptions_update_subscription_token', [ $this, 'update_subscription_token' ], 10, 3 );
		add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ $this, 'update_payment_method_for_subscriptions' ], 10, 3 );

		// AJAX handler for fetching payment tokens when customer changes.
		add_action( 'wp_ajax_wcpay_get_user_payment_tokens', [ $this, 'ajax_get_user_payment_tokens' ] );
	}

	/**
	 * Stops WC Subscriptions from updating the payment method for subscriptions.
	 *
	 * @param bool            $update_payment_method Whether to update the payment method.
	 * @param string          $new_payment_method The new payment method.
	 * @param WC_Subscription $_unused_subscription The subscription.
	 * @return bool
	 */
	public function update_payment_method_for_subscriptions( $update_payment_method, $new_payment_method, $_unused_subscription ) {
		// Skip if the change payment method request was not made yet.
		if ( ! isset( $_POST['_wcsnonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['_wcsnonce'] ), 'wcs_change_payment_method' ) ) {
			return $update_payment_method;
		}

		// Avoid interfering with use-cases not related to updating payment method for subscriptions.
		if ( ! $this->is_changing_payment_method_for_subscription() ) {
			return $update_payment_method;
		}

		// Avoid interfering with other payment gateways' operations.
		if ( $new_payment_method !== $this->id ) {
			return $update_payment_method;
		}

		// If the payment method is a saved payment method, we don't need to stop WC Subscriptions from updating it.
		if ( ( isset( $_POST[ 'wc-' . $new_payment_method . '-payment-token' ] ) && 'new' !== $_POST[ 'wc-' . $new_payment_method . '-payment-token' ] ) ) {
			return $update_payment_method;
		}

		return false;
	}

	/**
	 * Prepares the payment information object.
	 *
	 * @param Payment_Information $payment_information The payment information from parent gateway.
	 * @param int                 $order_id The order ID whose payment will be processed.
	 * @return Payment_Information An object, which describes the payment.
	 */
	protected function maybe_prepare_subscription_payment_information( $payment_information, $order_id ) {
		if ( ! $this->is_payment_recurring( $order_id ) ) {
			return $payment_information;
		}

		// Subs-specific behavior starts here.
		$payment_information->set_payment_type( Payment_Type::RECURRING() );
		// The payment method is always saved for subscriptions.
		$payment_information->must_save_payment_method_to_store();
		$payment_information->set_is_changing_payment_method_for_subscription( $this->is_changing_payment_method_for_subscription() );

		return $payment_information;
	}

	/**
	 * Returns a subscription that the order renews or resubscribes to in another currency than the order's.
	 *
	 * A renewal or resubscribe checked out through the cart is rebuilt from the subscription's own amounts, so
	 * WooPayments refuses to charge it in another currency unless the
	 * `wcpay_refuse_subscription_payment_in_another_currency` filter allows it.
	 *
	 * @param WC_Order $order                     The order being paid.
	 * @param bool     $is_woopay_preflight_check Whether this is a WooPay preflight check WooPay proved it sent.
	 *
	 * @return WC_Subscription|null The first subscription in another currency, or null.
	 */
	private function get_subscription_in_another_currency( $order, bool $is_woopay_preflight_check ) {
		// A subscription only reaches the gateway to change its payment method.
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) || wcs_is_subscription( $order ) ) {
			return null;
		}

		$subscriptions = array_values( wcs_get_subscriptions_for_order( $order, [ 'order_type' => [ 'renewal', 'resubscribe' ] ] ) );

		// WooPay's preflight check places the order before an early renewal or resubscribe is linked to its
		// subscription, so also read the cart the order was built from (an order built from the cart is in its currency).
		// Only there: on other routes, such as the order-pay page, the cart can hold a renewal unrelated to the order.
		if ( $is_woopay_preflight_check && WC()->cart instanceof WC_Cart && get_woocommerce_currency() === $order->get_currency() ) {
			$cart_items = [
				'subscription_renewal'     => wcs_cart_contains_renewal(),
				'subscription_resubscribe' => wcs_cart_contains_resubscribe(),
			];
			foreach ( $cart_items as $key => $cart_item ) {
				if ( isset( $cart_item[ $key ]['subscription_id'] ) ) {
					$subscriptions[] = wcs_get_subscription( $cart_item[ $key ]['subscription_id'] );
				}
			}
		}

		foreach ( $subscriptions as $subscription ) {
			if ( $subscription instanceof WC_Subscription && $subscription->get_currency() !== $order->get_currency() ) {
				return $subscription;
			}
		}

		return null;
	}

	/**
	 * Process a scheduled subscription payment.
	 *
	 * @param float    $amount The amount to charge.
	 * @param WC_Order $renewal_order A WC_Order object created to record the renewal payment.
	 */
	public function scheduled_subscription_payment( $amount, $renewal_order ) {

		// Exit early if the order belongs to a WCPay Subscription. The payment will be processed by the subscription via webhooks.
		if ( $this->is_wcpay_subscription_renewal_order( $renewal_order ) ) {
			return;
		}

		$token = $this->get_payment_token( $renewal_order );
		if ( is_null( $token ) && ! WC_Payments::is_network_saved_cards_enabled() ) {
			$token = $this->maybe_repair_renewal_order_payment_token( $renewal_order );
		}
		if ( is_null( $token ) && ! WC_Payments::is_network_saved_cards_enabled() ) {
			$renewal_order->add_order_note( 'Subscription renewal failed: No saved payment method found.' );
			Logger::error( 'There is no saved payment token for order #' . $renewal_order->get_id() );
			// TODO: Update to use Order_Service->mark_payment_failed.
			$renewal_order->update_status( 'failed' );
			return;
		}

		if ( $token instanceof WC_Payment_Token ) {
			$this->maybe_sync_renewal_customer_id( $renewal_order, $token );
		}

		$customer_id = $this->order_service->get_customer_id_for_order( $renewal_order );

		try {
			$payment_information = new Payment_Information( '', $renewal_order, Payment_Type::RECURRING(), $token, Payment_Initiated_By::MERCHANT(), null, null, '', $this->get_payment_method_to_use_for_intent(), $customer_id );
			$this->process_payment_for_order( null, $payment_information, true );
		} catch ( API_Exception $e ) {
			Logger::error( 'Error processing subscription renewal (payment method: ' . ( $token ? $token->get_token() : 'none' ) . '): ' . $e->getMessage() );
			// TODO: Update to use Order_Service->mark_payment_failed.
			$renewal_order->update_status( 'failed' );

			if ( ! empty( $payment_information ) ) {
				$formatted_amount = WC_Payments_Explicit_Price_Formatter::get_explicit_price(
					wc_price( $amount, [ 'currency' => WC_Payments_Utils::get_order_intent_currency( $renewal_order ) ] ),
					$renewal_order
				);

				if ( $this->is_unusable_saved_payment_method_error( $e ) ) {
					// Replace the raw, technical Stripe error with a clear, actionable note. The saved payment method
					// is rendered with get_display_name() (correct per token type) and wrapped in <strong> so it reads
					// as the method/identifier rather than blending into the prose; the raw pm_ id is kept in the log
					// above for debugging. States covered are described on is_unusable_saved_payment_method_error().
					// TRAPLAT-3995.
					$payment_method_name = $token ? $token->get_display_name() : '';
					$note                = '' !== $payment_method_name
						? sprintf(
							WC_Payments_Utils::esc_interpolated_html(
								/* translators: %1$s: the failed payment amount, %2$s: the saved payment method, e.g. "Visa ending in 4242 (expires 01/26)" */
								__( 'A payment of %1$s <strong>failed</strong>: the saved payment method <strong>%2$s</strong> can no longer be used. A new payment method is required.', 'woocommerce-payments' ),
								[ 'strong' => '<strong>' ]
							),
							$formatted_amount,
							esc_html( $payment_method_name )
						)
						: sprintf(
							WC_Payments_Utils::esc_interpolated_html(
								/* translators: %1$s: the failed payment amount */
								__( 'A payment of %1$s <strong>failed</strong>: the saved payment method can no longer be used. A new payment method is required.', 'woocommerce-payments' ),
								[ 'strong' => '<strong>' ]
							),
							$formatted_amount
						);
				} else {
					$error_details = esc_html( rtrim( $e->getMessage(), '.' ) );
					if ( $e instanceof API_Merchant_Exception ) {
						$error_details = $error_details . '. ' . esc_html( rtrim( $e->get_merchant_message(), '.' ) );
					}

					$note = sprintf(
						WC_Payments_Utils::esc_interpolated_html(
						/* translators: %1: the failed payment amount, %2: error message  */
							__(
								'A payment of %1$s <strong>failed</strong> to complete with the following message: <code>%2$s</code>.',
								'woocommerce-payments'
							),
							[
								'strong' => '<strong>',
								'code'   => '<code>',
							]
						),
						$formatted_amount,
						$error_details
					);
				}

				$renewal_order->add_order_note( $note );
			}
		}
	}

	/**
	 * Gives a renewal order its subscription's Stripe customer when that customer was repaired since and owns the card.
	 *
	 * A renewal keeps the customer it was created with. The admin "Retry Renewal Payment" action charges it without
	 * copying the subscription's payment details first, so a renewal created before the repair would fail again.
	 * The renewal moves only when the subscription's customer is the one stored for the card owner's user, so a
	 * renewal still holding another user's card keeps its own customer. This checks the user, not the Stripe
	 * attachment: it relies on a user's stored customer owning that user's saved cards. Unlike
	 * append_payment_meta(), the renewal keeps its own card, which may be an older card of the same user.
	 *
	 * @param WC_Order         $renewal_order The renewal order about to be charged.
	 * @param WC_Payment_Token $token         The card the renewal will be charged with.
	 */
	private function maybe_sync_renewal_customer_id( $renewal_order, WC_Payment_Token $token ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return;
		}

		$renewal_customer_id = $this->order_service->get_customer_id_for_order( $renewal_order );
		$owner_customer_id   = null;
		foreach ( wcs_get_subscriptions_for_renewal_order( $renewal_order ) as $subscription ) {
			if ( ! $subscription instanceof WC_Order ) {
				continue;
			}

			$subscription_customer_id = $this->order_service->get_customer_id_for_order( $subscription );
			if ( '' === $subscription_customer_id || $subscription_customer_id === $renewal_customer_id ) {
				continue;
			}

			$owner_customer_id = $owner_customer_id ?? $this->get_token_owner_customer_id( $renewal_order, $token );
			if ( $subscription_customer_id === $owner_customer_id ) {
				$this->set_order_customer_id( $renewal_order, $subscription_customer_id );
				return;
			}
		}
	}

	/**
	 * Attempts to repair a renewal order that is missing a token by using its subscription parent order.
	 *
	 * @param WC_Order $renewal_order The renewal order.
	 * @return WC_Payment_Token|null The repaired token, or null when repair is not possible.
	 */
	private function maybe_repair_renewal_order_payment_token( $renewal_order ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return null;
		}

		$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order->get_id() );
		$subscription  = reset( $subscriptions );
		if ( ! $subscription instanceof WC_Subscription ) {
			return null;
		}

		$parent_order = wc_get_order( $subscription->get_parent_id() );
		if ( ! $parent_order ) {
			return null;
		}

		$payment_method_id = $this->order_service->get_payment_method_id_for_order( $parent_order );
		if ( empty( $payment_method_id ) ) {
			return null;
		}

		try {
			// The parent order is only a source for the payment method ID, never a write target:
			// attaching the token to it would fan the token out to every subscription that order
			// created (see maybe_add_token_to_subscription_order()), silently re-pointing sibling
			// subscriptions the customer has since moved to a different card.
			$token = $this->ensure_payment_method_token_for_order( $renewal_order, $payment_method_id, get_user_by( 'id', $subscription->get_customer_id() ) );

			$subscription_token = $this->get_payment_token( $subscription );
			if ( is_null( $subscription_token ) || $token->get_id() !== $subscription_token->get_id() ) {
				$subscription->add_payment_token( $token );
				$subscription->add_order_note(
					sprintf(
						/* translators: %s: the recovered payment method, e.g. "Visa ending in 4242 (expires 01/26)" */
						__( 'The saved payment method for this subscription was missing, so WooPayments restored %s from the original order to complete the renewal.', 'woocommerce-payments' ),
						$token->get_display_name()
					)
				);
			}

			$renewal_order->add_order_note( __( 'Recovered missing subscription payment method token from the parent order.', 'woocommerce-payments' ) );
			return $token;
		} catch ( Exception $e ) {
			Logger::error( 'Error repairing subscription renewal payment token for order #' . $renewal_order->get_id() . ': ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Determines whether an exception thrown while charging a renewal indicates that the saved
	 * payment method can no longer be used: it was removed/detached from its customer, its
	 * customer was deleted (leaving a dangling reference on the payment method), or it no longer
	 * exists on the account. Stripe reports these states with different error codes and messages
	 * and at different stages of intention creation, so this checks the known codes first and
	 * falls back to the known messages — which also keeps detection working when the platform
	 * has not yet shipped the clearer error code.
	 *
	 * @param API_Exception $e The exception thrown while processing the renewal payment.
	 * @return bool True when the saved payment method is no longer usable for the renewal.
	 */
	private function is_unusable_saved_payment_method_error( API_Exception $e ): bool {
		// Reliable, payment-method-specific code the platform returns once it ships the clearer error.
		if ( 'payment_method_no_longer_available' === $e->get_error_code() ) {
			return true;
		}

		// Fallback for states without a payment-method-specific code: the charge-confirmation failure carries
		// only a generic `invalid_request_error` code, and this also keeps detection working before the platform
		// ships `payment_method_no_longer_available`. Matching is intentionally case-insensitive (stripos).
		$message = $e->getMessage();
		foreach (
			[
				'must save this PaymentMethod to a customer',
				'No such PaymentMethod',
				'detached from a Customer',
				'may not be used again',
			] as $known_message
		) {
			if ( false !== stripos( $message, $known_message ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Adds the payment token from a failed renewal order to the provided subscription.
	 *
	 * @param WC_Subscription $subscription The subscription to be updated.
	 * @param WC_Order        $renewal_order The failed renewal order.
	 */
	public function update_failing_payment_method( $subscription, $renewal_order ) {
		$renewal_token = $this->get_payment_token( $renewal_order );
		if ( is_null( $renewal_token ) ) {
			$renewal_order->add_order_note( 'Unable to update subscription payment method: No valid payment token or method found.' );
			Logger::error( 'Failing subscription could not be updated: there is no saved payment token for order #' . $renewal_order->get_id() );
			return;
		}
		$this->add_token_to_order( $subscription, $renewal_token );

		// Copy the customer along with the token: Stripe charges a saved card only with the customer that owns it,
		// and later renewals inherit the subscription's customer, so a stale one would fail every renewal from now on.
		$renewal_customer_id = $this->order_service->get_customer_id_for_order( $renewal_order );
		if ( ! empty( $renewal_customer_id ) ) {
			$this->set_order_customer_id( $subscription, $renewal_customer_id );
		}
	}

	/**
	 * Return the payment meta data for this payment gateway.
	 *
	 * @param WC_Subscription $subscription The subscription order.
	 * @return array
	 */
	private function get_payment_meta( $subscription ) {
		$active_token = $this->get_payment_token( $subscription );

		return [
			self::$payment_method_meta_table => [
				self::$payment_method_meta_key => [
					'label' => __( 'Saved payment method', 'woocommerce-payments' ),
					'value' => empty( $active_token ) ? '' : (string) $active_token->get_id(),
				],
			],
		];
	}

	/**
	 * Append payment meta if order and subscription are using WCPay as payment method and if passed payment meta is an array.
	 *
	 * Also saves the subscription's Stripe customer ID on the order, with an order note when it changes, so the card
	 * copied to the order is charged with the customer that owns it.
	 *
	 * @param array           $payment_meta Associative array of meta data required for automatic payments.
	 * @param WC_Order        $order        The subscription's related order.
	 * @param WC_Subscription $subscription The subscription order.
	 * @return array
	 */
	public function append_payment_meta( $payment_meta, $order, $subscription ) {
		// Check if both order and subscription should be handled by this gateway.
		if ( ! $this->should_handle_order( $order ) || ! $this->should_handle_order( $subscription ) ) {
			return $payment_meta;
		}

		if ( ! is_array( $payment_meta ) ) {
			return $payment_meta;
		}

		// Subscriptions copies the card to an unpaid renewal order before a retry or after a card update. Without a
		// card to copy, the order keeps its own card, so it keeps the customer that goes with it.
		$subscription_customer_id = $this->order_service->get_customer_id_for_order( $subscription );
		if ( '' !== $subscription_customer_id && null !== $this->get_payment_token( $subscription ) && ! $this->is_stripe_billing_subscription( $subscription ) ) {
			$this->set_order_customer_id( $order, $subscription_customer_id );
		}

		return array_merge( $payment_meta, $this->get_payment_meta( $subscription ) );
	}

	/**
	 * Include the payment meta data required to process automatic recurring payments so that store managers can
	 * manually set up automatic recurring payments for a customer via the Edit Subscriptions screen in 2.0+.
	 *
	 * @param array           $payment_meta Associative array of meta data required for automatic payments.
	 * @param WC_Subscription $subscription The subscription order.
	 * @return array
	 */
	public function add_subscription_payment_meta( $payment_meta, $subscription ) {
		// Add payment meta for all reusable WCPay gateways (card, Amazon Pay).
		foreach ( $this->get_reusable_wcpay_gateway_ids() as $gateway_id ) {
			$payment_meta[ $gateway_id ] = $this->get_payment_meta( $subscription );

			// Display select element on newer Subscriptions versions.
			add_action(
				sprintf(
					'woocommerce_subscription_payment_meta_input_%s_%s_%s',
					$gateway_id,
					self::$payment_method_meta_table,
					self::$payment_method_meta_key
				),
				[ $this, 'render_custom_payment_meta_input' ],
				10,
				3
			);
		}

		return $payment_meta;
	}

	/**
	 * Validate the payment meta data required to process automatic recurring payments so that store managers can
	 * manually set up automatic recurring payments for a customer via the Edit Subscriptions screen in 2.0+.
	 *
	 * @param string          $payment_gateway_id The ID of the payment gateway to validate.
	 * @param array           $payment_meta       Associative array of meta data required for automatic payments.
	 * @param WC_Subscription $subscription       The subscription order.
	 *
	 * @throws Invalid_Payment_Method_Exception When $payment_meta is not valid.
	 */
	public function validate_subscription_payment_meta( $payment_gateway_id, $payment_meta, $subscription ) {
		// Validate for all reusable WCPay gateways (card, Amazon Pay).
		if ( ! $this->is_reusable_wcpay_gateway( $payment_gateway_id ) ) {
			return;
		}

		if ( empty( $payment_meta[ self::$payment_method_meta_table ][ self::$payment_method_meta_key ]['value'] ) ) {
			throw new Invalid_Payment_Method_Exception(
				__( 'A customer saved payment method was not selected for this order.', 'woocommerce-payments' ),
				'payment_method_not_selected'
			);
		}

		$token = WC_Payment_Tokens::get( $payment_meta[ self::$payment_method_meta_table ][ self::$payment_method_meta_key ]['value'] );

		if ( empty( $token ) ) {
			throw new Invalid_Payment_Method_Exception(
				__( 'The saved payment method selected is invalid or does not exist.', 'woocommerce-payments' ),
				'payment_method_token_not_found'
			);
		}

		if ( $subscription->get_user_id() !== $token->get_user_id() ) {
			throw new Invalid_Payment_Method_Exception(
				__( 'The saved payment method selected does not belong to this order\'s customer.', 'woocommerce-payments' ),
				'payment_method_token_not_owned'
			);
		}
	}

	/**
	 * Saves the payment token to the order.
	 *
	 * @param WC_Order         $order The order.
	 * @param WC_Payment_Token $token The token to save.
	 */
	public function maybe_add_token_to_subscription_order( $order, $token ) {
		if ( $this->is_subscriptions_enabled() ) {
			$subscriptions = wcs_get_subscriptions_for_order( $order->get_id() );
			if ( is_array( $subscriptions ) ) {
				foreach ( $subscriptions as $subscription ) {
					$payment_token = $this->get_payment_token( $subscription );
					if ( is_null( $payment_token ) || $token->get_id() !== $payment_token->get_id() ) {
						$subscription->add_payment_token( $token );
					}
				}
			}
		}
	}

	/**
	 * Save subscriptions payment_method metadata to the order tokens when its type is wc_order_tokens.
	 *
	 * @param WC_Subscription $subscription The subscription to be updated.
	 * @param string          $table        Where to store and retrieve the metadata.
	 * @param string          $meta_key     Meta key to be updated.
	 * @param string          $meta_value   Meta value to be updated.
	 */
	public function save_meta_in_order_tokens( $subscription, $table, $meta_key, $meta_value ) {
		if ( self::$payment_method_meta_table !== $table || self::$payment_method_meta_key !== $meta_key ) {
			return;
		}

		$token = WC_Payment_Tokens::get( $meta_value );

		if ( empty( $token ) ) {
			return;
		}

		$previous_token = $this->get_payment_token( $subscription );
		$this->add_token_to_order( $subscription, $token );

		// Subscriptions saves payment meta on every subscription save, so only a card the admin actually changed
		// may move the customer. Otherwise an unrelated save could replace a customer that owns the card.
		// The same hook also copies a subscription's card to an unpaid renewal order; append_payment_meta() has
		// already given that order its subscription's customer, so only subscriptions are updated here.
		if ( ! wcs_is_subscription( $subscription )
			|| $this->is_stripe_billing_subscription( $subscription )
			|| ( null !== $previous_token && $previous_token->get_id() === $token->get_id() )
		) {
			return;
		}

		// Without a customer for the owner, keep the stored one: an empty ID would make the next renewal create a
		// new customer, which can't own this card either.
		$customer_id = $this->get_token_owner_customer_id( $subscription, $token );
		if ( '' !== $customer_id ) {
			$this->set_order_customer_id( $subscription, $customer_id );
		}
	}

	/**
	 * Returns the Stripe customer of a saved card's owner, or an empty string when it can't be trusted.
	 *
	 * Stripe charges a saved card only with the customer that owns it, so callers compare this with the customer
	 * stored on the order. An empty string means the caller must keep the stored customer.
	 *
	 * @param WC_Order         $order The subscription or renewal order the card is saved on.
	 * @param WC_Payment_Token $token The card.
	 *
	 * @return string
	 */
	private function get_token_owner_customer_id( $order, WC_Payment_Token $token ): string {
		// User 0 would make the lookup fall back to the session, which in admin is the admin's own customer.
		$user_id = (int) $token->get_user_id();
		if ( 0 === $user_id ) {
			return '';
		}

		// Customer IDs differ between test and live mode, so a lookup in the other mode would return the wrong one.
		$order_mode   = $this->get_stored_payment_mode( $order );
		$current_mode = WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION;
		if ( '' !== $order_mode && $current_mode !== $order_mode ) {
			return '';
		}

		return (string) $this->customer_service->get_customer_id_by_user_id( $user_id );
	}

	/**
	 * Returns the mode a subscription or order was paid in, or an empty string when it is unknown.
	 *
	 * Subscriptions created at checkout copy the order's meta before the payment records its mode, so they often
	 * have none of their own; their parent order has it. An unpaid renewal order has no mode until it is paid, so
	 * its subscription's mode is used.
	 *
	 * @param WC_Order $order The subscription or order.
	 *
	 * @return string
	 */
	private function get_stored_payment_mode( $order ): string {
		$mode = $this->get_own_or_parent_payment_mode( $order );
		if ( '' !== $mode || ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return $mode;
		}

		foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			$mode = $subscription instanceof WC_Order ? $this->get_own_or_parent_payment_mode( $subscription ) : '';
			if ( '' !== $mode ) {
				return $mode;
			}
		}

		return '';
	}

	/**
	 * Whether a subscription is billed through Stripe Billing (WooPayments Subscriptions).
	 *
	 * Only the subscription's own meta is authoritative: unlinking or migrating a subscription removes it there,
	 * while renewal orders created earlier keep their copy. Renewals are checked through their subscriptions by
	 * is_wcpay_subscription_renewal_order() before they are charged. Unlike that check, this one also treats a
	 * subscription as Stripe Billing on a duplicate (staging) site, so card changes there leave its customer alone.
	 *
	 * @param WC_Order $subscription The subscription.
	 *
	 * @return bool
	 */
	private function is_stripe_billing_subscription( $subscription ): bool {
		return class_exists( 'WC_Payments_Subscription_Service' )
			&& $subscription->meta_exists( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY );
	}

	/**
	 * Returns the mode stored on an order, or on its parent order when it has none.
	 *
	 * @param WC_Order $order The subscription or order.
	 *
	 * @return string
	 */
	private function get_own_or_parent_payment_mode( $order ): string {
		$mode = (string) $order->get_meta( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, true );
		if ( '' !== $mode || ! is_callable( [ $order, 'get_parent' ] ) ) {
			return $mode;
		}

		$parent = $order->get_parent();

		return $parent instanceof WC_Order ? (string) $parent->get_meta( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, true ) : '';
	}

	/**
	 * Stores the Stripe customer ID on a subscription or order, with a note when it changes.
	 *
	 * @param WC_Order $order       The subscription or order to update.
	 * @param string   $customer_id The Stripe customer ID that owns the payment method.
	 */
	private function set_order_customer_id( $order, string $customer_id ) {
		$previous_customer_id = $this->order_service->get_customer_id_for_order( $order );
		if ( $previous_customer_id === $customer_id ) {
			return;
		}

		$this->order_service->set_customer_id_for_order( $order, $customer_id );
		$order->add_order_note(
			sprintf(
				/* translators: %1$s: previous Stripe customer ID, %2$s: new Stripe customer ID. */
				__( 'WooPayments changed the Stripe customer ID from %1$s to %2$s to match the payment method.', 'woocommerce-payments' ),
				esc_html( '' === $previous_customer_id ? __( '(none)', 'woocommerce-payments' ) : $previous_customer_id ),
				esc_html( $customer_id )
			)
		);
	}

	/**
	 * Loads the subscription edit page script with user cards to hijack the payment method input and
	 * transform it into a select element.
	 *
	 * @param WC_Order $order The WC Order.
	 */
	public function add_payment_method_select_to_subscription_edit( $order ) {
		// Do not load the script if the order is not a subscription.
		if ( ! wcs_is_subscription( $order ) ) {
			return;
		}

		WC_Payments::register_script_with_dependencies( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'dist/subscription-edit-page' );

		wp_set_script_translations( 'WCPAY_SUBSCRIPTION_EDIT_PAGE', 'woocommerce-payments' );

		wp_enqueue_script( 'WCPAY_SUBSCRIPTION_EDIT_PAGE' );
	}

	/**
	 * Override the payment method display for Link subscriptions in all contexts.
	 *
	 * Link uses the card gateway (woocommerce_payments), so the gateway title is "Card".
	 * This replaces it with the Link token's display name (e.g. "Link (r***@r***.com)").
	 *
	 * @param string          $payment_method_to_display Default payment method to display.
	 * @param WC_Subscription $subscription              Subscription object.
	 *
	 * @return string Payment method string to display.
	 */
	public function maybe_override_link_subscription_payment_method_display( $payment_method_to_display, $subscription ) {
		try {
			if ( ! $this->should_handle_order( $subscription ) ) {
				return $payment_method_to_display;
			}

			$token = $this->get_payment_token( $subscription );
			if ( $token instanceof \WC_Payment_Token_WCPay_Link ) {
				return $token->get_display_name();
			}

			return $payment_method_to_display;
		} catch ( \Exception $e ) {
			return $payment_method_to_display;
		}
	}

	/**
	 * Render the payment method used for a subscription in My Account pages
	 *
	 * @param string          $payment_method_to_display Default payment method to display.
	 * @param WC_Subscription $subscription              Subscription object.
	 *
	 * @return string Payment method string to display in UI.
	 */
	public function maybe_render_subscription_payment_method( $payment_method_to_display, $subscription ) {
		try {
			// Use should_handle_order() to check if this gateway should render the payment method.
			// This allows the base gateway to render payment methods for Amazon Pay subscriptions too.
			if ( ! $this->should_handle_order( $subscription ) ) {
				return $payment_method_to_display;
			}

			$token = $this->get_payment_token( $subscription );

			if ( is_null( $token ) ) {
				Logger::info( 'There is no saved payment token for subscription #' . $subscription->get_id() );
			} else {
				$payment_method_to_display = $token->get_display_name();
			}

			return $payment_method_to_display;
		} catch ( \Exception $e ) {
			Logger::error( 'Failed to get payment method for subscription  #' . $subscription->get_id() . ' ' . $e );
			return $payment_method_to_display;
		}
	}

	/**
	 * Hide "Change payment" button for manual subscriptions with non-reusable payment methods.
	 * These subscriptions use the "Renew now" flow where customers choose a payment method at renewal time.
	 *
	 * @param array           $actions      The subscription actions.
	 * @param WC_Subscription $subscription The subscription object.
	 * @return array The modified actions array.
	 */
	public function maybe_hide_change_payment_for_manual_subscriptions( $actions, $subscription ) {
		// Only process manual subscriptions with non-reusable payment methods.
		$original_payment_method_id = $subscription->get_meta( '_wcpay_original_payment_method_id', true );

		if ( $subscription->is_manual() && ! empty( $original_payment_method_id ) ) {
			// Remove the "Change payment" action since they'll choose payment method during renewal.
			unset( $actions['change_payment_method'] );
		}

		return $actions;
	}

	/**
	 * Hide "Auto renew" toggle for manual subscriptions with non-reusable payment methods.
	 *
	 * @param array $allcaps List of user capabilities.
	 * @param array $caps    Which capabilities are being checked.
	 * @param array $args    Arguments, in our case user ID and subscription ID.
	 * @return array
	 */
	public function maybe_hide_auto_renew_toggle_for_manual_subscriptions( $allcaps, $caps, $args ) {
		if ( ! isset( $caps[0] ) || 'toggle_shop_subscription_auto_renewal' !== $caps[0] ) {
			// Do not interfere with other capabilities.
			return $allcaps;
		}

		if ( ! isset( $args[2] ) ) {
			return $allcaps;
		}
		$subscription = wcs_get_subscription( $args[2] );
		if ( ! $subscription ) {
			return $allcaps;
		}
		// Only process manual subscriptions with non-reusable payment methods.
		$original_payment_method_id = $subscription->get_meta( '_wcpay_original_payment_method_id', true );

		if ( $subscription->is_manual() && ! empty( $original_payment_method_id ) ) {
			// Remove the capability as this subscription won't work with automatic renewals.
			unset( $allcaps['toggle_shop_subscription_auto_renewal'] );
		}

		return $allcaps;
	}

	/**
	 * AJAX handler to fetch payment tokens for a user.
	 *
	 * @return void
	 */
	public function ajax_get_user_payment_tokens() {
		check_ajax_referer( 'wcpay-subscription-edit', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to perform this action.', 'woocommerce-payments' ) ], 403 );
			return;
		}

		$user_id    = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$gateway_id = isset( $_POST['gateway_id'] ) ? sanitize_text_field( wp_unslash( $_POST['gateway_id'] ) ) : null;

		if ( $user_id <= 0 ) {
			wp_send_json_success( [ 'tokens' => [] ] );
			return;
		}

		// Verify user exists.
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			wp_send_json_error( [ 'message' => __( 'Invalid user ID.', 'woocommerce-payments' ) ], 400 );
			return;
		}

		// Validating the gateway_id - only allow reusable WCPay gateways.
		if ( null !== $gateway_id && ! $this->is_reusable_wcpay_gateway( $gateway_id ) ) {
			$gateway_id = null; // Fall back to the default card gateway.
		}

		$tokens = $this->get_user_formatted_tokens_array( $user_id, $gateway_id );
		wp_send_json_success( [ 'tokens' => $tokens ] );
	}

	/**
	 * Outputs a select element to be used for the Subscriptions payment meta token selection.
	 *
	 * @param WC_Subscription $subscription The subscription object.
	 * @param string          $field_id     The field_id to add to the select element.
	 * @param string          $field_value  The field_value to be selected by default.
	 */
	public function render_custom_payment_meta_input( $subscription, $field_id, $field_value ) {
		// Make sure that we are either working with integers or null.
		$field_value = ctype_digit( $field_value )
			? absint( $field_value )
			: (
				is_int( $field_value )
					? $field_value
					: null
			);

		$user_id = $subscription->get_user_id();

		// Extract the gateway ID from the field_id which follows the pattern:
		// _payment_method_meta[{gateway_id}][{table}][{key}]
		// This ensures we show tokens for the gateway being rendered, not the subscription's current gateway.
		$token_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID; // Default to card.
		if ( preg_match( '/\[([^\]]+)\]/', $field_id, $matches ) ) {
			$extracted_gateway_id = $matches[1];
			if ( $this->is_reusable_wcpay_gateway( $extracted_gateway_id ) ) {
				$token_gateway_id = $extracted_gateway_id;
			}
		}

		$disabled      = false;
		$selected      = null;
		$options       = [];
		$prepared_data = [
			'value'     => $field_value,
			'userId'    => $user_id,
			'tokens'    => [],
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'wcpay-subscription-edit' ),
			'gatewayId' => $token_gateway_id,
		];

		if ( $user_id > 0 ) {
			$tokens = $this->get_user_formatted_tokens_array( $user_id, $token_gateway_id );
			foreach ( $tokens as $token ) {
				$options[ $token['tokenId'] ] = $token['displayName'];
				if ( $field_value === $token['tokenId'] || ( ! $field_value && $token['isDefault'] ) ) {
					$selected = $token['tokenId'];
				}
			}

			$prepared_data['tokens'] = $tokens;

			if ( empty( $options ) ) {
				$options[0] = __( 'No payment methods found for customer', 'woocommerce-payments' );
				$disabled   = true;
			}
		} else {
			$options[0] = __( 'Please select a customer first', 'woocommerce-payments' );
			$selected   = 0;
			$disabled   = true;
		}
		?>
		<span class="wcpay-subscription-payment-method" data-wcpay-pm-selector="<?php echo esc_attr( wp_json_encode( $prepared_data ) ); ?>">
			<select name="<?php echo esc_attr( $field_id ); ?>" id="<?php echo esc_attr( $field_id ); ?>">
				<?php if ( $field_value && $field_value !== $selected ) : ?>
					<option value="" selected disabled><?php echo esc_html__( 'Please select a payment method', 'woocommerce-payments' ); ?></option>
				<?php endif; ?>
				<?php foreach ( $options as $token_id => $display_name ) : ?>
					<option value="<?php echo esc_attr( $token_id ); ?>" <?php selected( $token_id, $selected ); ?> <?php echo disabled( $disabled ); ?>>
						<?php echo esc_html( $display_name ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</span>
		<?php
	}

	/**
	 * Add specific data like last 4 digit of wcpay payment gateway
	 *
	 * @param string          $old_payment_method_title Payment method title, eg: Credit card.
	 * @param string          $old_payment_method Payment gateway id.
	 * @param WC_Subscription $subscription The subscription order.
	 * @return string
	 */
	public function get_specific_old_payment_method_title( $old_payment_method_title, $old_payment_method, $subscription ) {
		// make sure payment method is wcpay's.
		if ( 0 !== strpos( $old_payment_method, WC_Payment_Gateway_WCPay::GATEWAY_ID ) ) {
			return $old_payment_method_title;
		}

		if ( $this->is_changing_payment_method_for_subscription() ) {
			$token_ids = $subscription->get_payment_tokens();
			// since old payment must be the second to last saved payment...
			if ( count( $token_ids ) < 2 ) {
				return $old_payment_method_title;
			}

			$second_to_last_token_id = $token_ids[ count( $token_ids ) - 2 ];
			$token                   = WC_Payment_Tokens::get( $second_to_last_token_id );

			return $this->get_payment_method_title_from_token( $token, $old_payment_method_title );
		} else {
			$last_order_id = $subscription->get_last_order();
			if ( ! $last_order_id ) {
				return $old_payment_method_title;
			}

			$last_order = wc_get_order( $last_order_id );
			$token_ids  = $last_order->get_payment_tokens();
			// since old payment must be the second to last saved payment...
			if ( count( $token_ids ) < 2 ) {
				return $old_payment_method_title;
			}

			$second_to_last_token_id = $token_ids[ count( $token_ids ) - 2 ];
			$token                   = WC_Payment_Tokens::get( $second_to_last_token_id );

			return $this->get_payment_method_title_from_token( $token, $old_payment_method_title );
		}
	}

	/**
	 * Add specific data like last 4 digit of wcpay payment gateway
	 *
	 * @param string          $new_payment_method_title Payment method title, eg: Credit card.
	 * @param string          $new_payment_method Payment gateway id.
	 * @param WC_Subscription $subscription The subscription order.
	 * @return string
	 */
	public function get_specific_new_payment_method_title( $new_payment_method_title, $new_payment_method, $subscription ) {
		// make sure payment method is wcpay's (including split gateways like Amazon Pay).
		if ( 0 !== strpos( $new_payment_method, WC_Payment_Gateway_WCPay::GATEWAY_ID ) ) {
			return $new_payment_method_title;
		}

		if ( $this->is_changing_payment_method_for_subscription() ) {
			$order = $subscription;
		} else {
			$last_order_id = $subscription->get_last_order();
			if ( ! $last_order_id ) {
				return $new_payment_method_title;
			}
			$order = wc_get_order( $last_order_id );
		}

		try {
			$payment_information = $this->prepare_payment_information( $order );
		} catch ( Exception $e ) {
			return $new_payment_method_title;
		}

		if ( $payment_information->is_using_saved_payment_method() ) {
			$token = $payment_information->get_payment_token();

			return $this->get_payment_method_title_from_token( $token, $new_payment_method_title );
		} else {
			try {
				$payment_method_id = $payment_information->get_payment_method();
				$payment_method    = $this->payments_api_client->get_payment_method( $payment_method_id );
				if ( ! empty( $payment_method['card']['last4'] ) ) {
					// translators: 1: payment method likely credit card, 2: last 4 digit.
					return sprintf( __( '%1$s ending in %2$s', 'woocommerce-payments' ), $new_payment_method_title, $payment_method['card']['last4'] );
				}
				if ( ! empty( $payment_method['amazon_pay']['email'] ) ) {
					// translators: 1: payment method (Amazon Pay), 2: redacted customer email.
					return sprintf( __( '%1$s (%2$s)', 'woocommerce-payments' ), $new_payment_method_title, $payment_method['amazon_pay']['email'] );
				}
				if ( ! empty( $payment_method['link']['email'] ) ) {
					// Link uses the card gateway, so $new_payment_method_title is "Card". Use the Link brand name
					// instead, which is country-aware ("Onelink" for GB, "Link" elsewhere).
					// translators: 1: payment method (Link or Onelink), 2: customer email.
					return sprintf( __( '%1$s (%2$s)', 'woocommerce-payments' ), LinkDefinition::get_title( $this->get_account_country() ), $payment_method['link']['email'] );
				}
			} catch ( Exception $e ) {
				Logger::error( $e );
			}
		}

		return $new_payment_method_title;
	}

	/**
	 * When an order is created/updated, we want to add an ActionScheduler job to send this data to
	 * the payment server.
	 *
	 * @param int           $order_id  The ID of the order that has been created.
	 * @param WC_Order|null $order     The order that has been created.
	 *
	 * @throws Order_Not_Found_Exception
	 */
	public function maybe_schedule_subscription_order_tracking( $order_id, $order = null ) {
		if ( ! $this->is_subscriptions_enabled() ) {
			return;
		}

		$save_meta_data = false;

		if ( is_null( $order ) ) {
			$order = wc_get_order( $order_id );
		}

		// An order paid with another gateway can still have cards attached by an earlier WooPayments attempt.
		// Copying one back would undo WC_Payments_Order_Service::maybe_remove_payment_details_for_other_gateway().
		if ( ! $order || 0 !== strpos( (string) $order->get_payment_method(), WC_Payment_Gateway_WCPay::GATEWAY_ID ) ) {
			return;
		}

		$payment_token = $this->get_payment_token( $order );

		// If we can't get the payment token for this order, then we check if we already have a payment token
		// set in the order metadata. If we don't, then we try and get the parent order's token from the metadata.
		if ( is_null( $payment_token ) ) {
			if ( empty( $this->order_service->get_payment_method_id_for_order( $order ) ) ) {
				$parent_order = wc_get_order( $order->get_parent_id() );
				if ( $parent_order ) {
					$parent_payment_method_id = $this->order_service->get_payment_method_id_for_order( $parent_order );
				}
				// If there is no parent order, or the parent order doesn't have the metadata set, then we cannot track this order.
				if ( empty( $parent_order ) || empty( $parent_payment_method_id ) ) {
					return;
				}

				$this->order_service->set_payment_method_id_for_order( $order, $parent_payment_method_id );
				$save_meta_data = true;
			}
		} elseif ( $this->order_service->get_payment_method_id_for_order( $order ) !== $payment_token->get_token() ) {
			// If the payment token stored in the metadata already doesn't reflect the latest token, update it.
			$this->order_service->set_payment_method_id_for_order( $order, $payment_token->get_token() );
			$save_meta_data = true;
		}

		// If the stripe customer ID metadata isn't set for this order, try and get this data from the metadata of the parent order.
		if ( empty( $this->order_service->get_customer_id_for_order( $order ) ) ) {
			$parent_order = wc_get_order( $order->get_parent_id() );
			if ( $parent_order ) {
				$parent_customer_id = $this->order_service->get_customer_id_for_order( $parent_order );
			}
			if ( ! empty( $parent_order ) && ! empty( $parent_customer_id ) ) {
				$this->order_service->set_customer_id_for_order( $order, $parent_customer_id );
				$save_meta_data = true;
			}
		}

		// If we need to, save our changes to the metadata for this order.
		if ( $save_meta_data ) {
			$order->save_meta_data();
		}
	}

	/**
	 * Action called when a renewal order is created, allowing us to strip metadata that we do not
	 * want it to inherit from the parent order.
	 *
	 * @param string $order_meta_query The metadata query (a valid SQL query).
	 * @param int    $_unused_to_order         The renewal order.
	 * @param int    $_unused_from_order       The source (parent) order.
	 *
	 * @return string
	 */
	public function update_renewal_meta_data( $order_meta_query, $_unused_to_order, $_unused_from_order ) {
		$excluded_keys     = array_merge( [ '_new_order_tracking_complete' ], $this->get_single_payment_meta_keys() );
		$order_meta_query .= " AND `meta_key` NOT IN ('" . implode( "', '", $excluded_keys ) . "')";

		return $order_meta_query;
	}

	/**
	 * Removes the data that we don't need to copy to renewal orders.
	 *
	 * @param array $order_data Renewal order data.
	 *
	 * @return array The renewal order data with the data we don't want copied removed
	 */
	public function remove_data_renewal_order( $order_data ) {
		unset( $order_data['_new_order_tracking_complete'] );
		return $order_data;
	}

	/**
	 * Keeps a single payment's details out of anything Subscriptions copies from an order or subscription.
	 *
	 * A retried checkout would otherwise pass the earlier attempt's intent to every renewal.
	 *
	 * @param array $data The data Subscriptions is about to copy.
	 *
	 * @return array
	 */
	public function remove_single_payment_data( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( $this->get_single_payment_meta_keys() as $meta_key ) {
			unset( $data[ $meta_key ] );
		}

		return $data;
	}

	/**
	 * Meta keys tied to one payment, unlike the reusable payment method renewals need.
	 *
	 * @return string[]
	 */
	private function get_single_payment_meta_keys(): array {
		return [
			WC_Payments_Order_Service::INTENT_ID_META_KEY,
			WC_Payments_Order_Service::COMPLETED_INTENT_ID_META_KEY,
			WC_Payments_Order_Service::INTENTION_STATUS_META_KEY,
			WC_Payments_Order_Service::CHARGE_ID_META_KEY,
			WC_Payments_Order_Service::WCPAY_PAYMENT_TRANSACTION_ID_META_KEY,
			WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_META_KEY,
			WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_CHARGE_ID_META_KEY,
			WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY,
			WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_CURRENCY_META_KEY,
			'_wcpay_net',
			// These describe one takeover of this order by another gateway, not a payment to carry to a
			// subscription or its renewals.
			WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY,
			WC_Payments_Order_Service::SUPERSEDED_INTENT_IDS_META_KEY,
			WC_Payments_Order_Service::SUPERSEDED_PAYMENT_SUCCEEDED_META_KEY,
			// Declines count against the order they happened on. Copied, they would limit renewals after one decline.
			Session_Rate_Limiter::DECLINED_CARD_REGISTRY_META_KEY,
			// WooCommerce's payment mode (11.5+) belongs to the charge that recorded it. A renewal that keeps no
			// gateway, such as a $0 or manual one, would otherwise count as a test order in the WC Tracker.
			'_wc_payment_mode',
		];
	}

	/**
	 * Adds the failed SCA auth email to WooCommerce.
	 *
	 * @param WC_Email[] $email_classes All existing emails.
	 * @return WC_Email[]
	 */
	public function add_emails( $email_classes ) {
		include_once __DIR__ . '/class-wc-payments-email-failed-renewal-authentication.php';
		include_once __DIR__ . '/class-wc-payments-email-failed-authentication-retry.php';
		$failed_renewal_authentication = new WC_Payments_Email_Failed_Renewal_Authentication( $email_classes );
		$failed_renewal_authentication->init_hooks();
		$email_classes['WC_Payments_Email_Failed_Renewal_Authentication'] = $failed_renewal_authentication;

		$failed_authentication_retry = new WC_Payments_Email_Failed_Authentication_Retry();
		$failed_authentication_retry->init_hooks();
		$email_classes['WC_Payments_Email_Failed_Authentication_Retry'] = $failed_authentication_retry;

		return $email_classes;
	}

	/**
	 * Update the specified subscription's payment token with a new token.
	 *
	 * @param bool             $updated      Whether the token was updated.
	 * @param WC_Subscription  $subscription The subscription whose payment token need to be updated.
	 * @param WC_Payment_Token $new_token    The new payment token to be used for the specified subscription.
	 *
	 * @return bool Whether this function updates the token or not.
	 */
	public function update_subscription_token( $updated, $subscription, $new_token ) {
		$token_gateway_id = $new_token->get_gateway_id();

		// Check if the token belongs to a reusable WCPay gateway.
		// Only the base gateway processes this hook, so we handle all reusable gateway tokens.
		if ( WC_Payment_Gateway_WCPay::GATEWAY_ID !== $this->id || ! $this->is_reusable_wcpay_gateway( $token_gateway_id ) ) {
			return $updated;
		}

		// Set the subscription payment method to match the token's gateway.
		$subscription->set_payment_method( $token_gateway_id );
		$subscription->update_meta_data( '_payment_method_id', $new_token->get_token() );
		$subscription->add_payment_token( $new_token );
		$subscription->save();

		return true;
	}

	/**
	 * Checks if a renewal order is linked to a WCPay subscription.
	 *
	 * @param WC_Order $renewal_order The renewal order to check.
	 *
	 * @return bool True if the renewal order is linked to a renewal order. Otherwise false.
	 */
	private function is_wcpay_subscription_renewal_order( WC_Order $renewal_order ) {
		// Renewal orders copy metadata from the parent subscription, so we can first check if it has the `_wcpay_subscription_id` meta.
		if ( ! class_exists( 'WC_Payments_Subscription_Service' ) || ! $renewal_order->meta_exists( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY ) ) {
			return false;
		}

		// Confirm the renewal order is linked to a subscription which is a WCPay Subscription.
		foreach ( wcs_get_subscriptions_for_renewal_order( $renewal_order ) as $subscription ) {
			if ( WC_Payments_Subscription_Service::is_wcpay_subscription( $subscription ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get card mandate parameters for the order payment intent if needed.
	 * Only required for subscriptions creation for cards issued in India.
	 * More details https://wp.me/pc4etw-ky
	 *
	 * @param WC_Order $order The subscription order.
	 * @return array Params to be included or empty array.
	 */
	public function get_mandate_params_for_order( WC_Order $order ): array {
		$result = [];

		if ( ! $this->is_subscriptions_enabled() ) {
			return $result;
		}
		$subscriptions = wcs_get_subscriptions_for_order( $order->get_id() );
		$subscription  = reset( $subscriptions );

		if ( ! $subscription ) {
			return $result;
		}

		// TEMP Fix – Stripe validates mandate params for cards not
		// issued by Indian banks. Apply them only for INR as Indian banks
		// only support it for now.
		$currency = $order->get_currency();
		if ( 'INR' !== $currency ) {
			return $result;
		}

		// Get total by adding only subscriptions and get rid of any other product or fee.
		$subs_amount = 0.0;
		foreach ( $subscriptions as $sub ) {
			$subs_amount += $sub->get_total();
		}

		$amount = WC_Payments_Utils::prepare_amount( $subs_amount, $order->get_currency() );

		// TEMP Fix – Prevent stale free subscription data to throw
		// an error due amount < 1.
		if ( 0 === $amount ) {
			return $result;
		}

		$result['setup_future_usage']                                = 'off_session';
		$result['payment_method_options']['card']['mandate_options'] = [
			'reference'       => $order->get_id(),
			'amount'          => $amount,
			'amount_type'     => 'fixed',
			'start_date'      => $subscription->get_time( 'date_created' ),
			'interval'        => $subscription->get_billing_period(),
			'interval_count'  => $subscription->get_billing_interval(),
			'supported_types' => [ 'india' ],
		];

		// Multiple subscriptions per order needs:
		// - Set amount type to maximum, to allow renews of any amount under the order total.
		// - Set interval to sporadic, to not follow any specific interval.
		// - Unset interval count, because it doesn't apply anymore.
		if ( 1 < count( $subscriptions ) ) {
			$result['card']['mandate_options']['amount_type'] = 'maximum';
			$result['card']['mandate_options']['interval']    = 'sporadic';
			if ( isset( $result['card']['mandate_options']['interval_count'] ) ) {
				unset( $result['card']['mandate_options']['interval_count'] );
			}
		}

		return $result;
	}

	/**
	 * Add an order note if the renew intent customer notification requires the merchant to authenticate the payment.
	 * The note includes the charge attempt date and let the merchant know the need of an off-session step by the customer.
	 *
	 * @param WC_Order $order The renew order.
	 * @param array    $processing Processing state from Stripe's intent response.
	 * @return void
	 */
	public function maybe_add_customer_notification_note( WC_Order $order, array $processing = [] ) {
		$approval_requested = $processing['card']['customer_notification']['approval_requested'] ?? false;
		$completes_at       = $processing['card']['customer_notification']['completes_at'] ?? null;
		if ( $approval_requested && $completes_at ) {
			$attempt_date = wp_date( get_option( 'date_format', 'F j, Y' ), $completes_at, wp_timezone() );
			$attempt_time = wp_date( get_option( 'time_format', 'g:i a' ), $completes_at, wp_timezone() );

			$note = sprintf(
			/* translators: 1) date in date_format or 'F j, Y'; 2) time in time_format or 'g:i a' */
				__( 'The customer must authorize this payment via a notification sent to them by the bank which issued their card. The authorization must be completed before %1$s at %2$s, when the charge will be attempted.', 'woocommerce-payments' ),
				$attempt_date,
				$attempt_time
			);

			$order->add_order_note( $note );
		}
	}

	/**
	 * Get mandate ID parameter to renewal payment if exists.
	 * Only required for subscriptions renewals for cards issued in India.
	 * More details https://wp.me/pc4etw-ky
	 *
	 * @param WC_Order $renewal_order The subscription renewal order.
	 * @return string Param to be included or empty array.
	 */
	public function get_mandate_param_for_renewal_order( WC_Order $renewal_order ): string {
		$subscriptions = wcs_get_subscriptions_for_renewal_order( $renewal_order->get_id() );
		$subscription  = reset( $subscriptions );

		if ( ! $subscription ) {
			return '';
		}

		$parent_order = wc_get_order( $subscription->get_parent_id() );

		if ( ! $parent_order ) {
			return '';
		}

		$mandate = $parent_order->get_meta( '_stripe_mandate_id', true );

		if ( empty( $mandate ) ) {
			return '';
		}

		return $mandate;
	}

	/**
	 * Force subscription to manual renewal if non-reusable payment method was used.
	 *
	 * @param WC_Subscription $subscription The subscription being created.
	 */
	public function maybe_force_subscription_to_manual( $subscription ) {
		// Only process WCPay subscriptions (including split UPE gateways like woocommerce_payments_ideal).
		$payment_method_id = $subscription->get_payment_method();
		if ( 0 !== strpos( $payment_method_id, WC_Payment_Gateway_WCPay::GATEWAY_ID ) ) {
			return;
		}

		// Check if this is a reusable payment method (card, Amazon Pay).
		// Reusable payment methods can be charged for subscription renewals, so no action needed.
		if ( $this->is_reusable_wcpay_gateway( $payment_method_id ) ) {
			return;
		}

		// This is a split UPE gateway (non-reusable payment method).
		// Extract the payment method type from the gateway ID (e.g., "ideal" from "woocommerce_payments_ideal").
		$payment_method_type = str_replace( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_', '', $payment_method_id );

		// Store the original payment method ID for reference.
		$subscription->update_meta_data( '_wcpay_original_payment_method_id', $payment_method_id );

		// Set to manual renewal (keep the original split payment method ID).
		$subscription->set_requires_manual_renewal( true );

		$subscription->save();

		// Add order note confirming the subscription was set to manual.
		$subscription->add_order_note(
			sprintf(
				/* translators: %s: payment method type */
				__( 'Subscription set to manual renewal because %s is a non-reusable payment method.', 'woocommerce-payments' ),
				$payment_method_type
			)
		);
	}

	/**
	 * Replaces a missing Stripe customer on a renewal's subscriptions, so the next renewal uses the right one.
	 *
	 * @param WC_Order $renewal_order     The renewal order.
	 * @param string   $payment_method_id The saved payment method Stripe accepted with the customer.
	 * @param string   $stale_customer_id The customer Stripe couldn't find.
	 * @param string   $customer_id       The customer Stripe accepted.
	 */
	private function replace_stale_subscription_customer_id( $renewal_order, string $payment_method_id, string $stale_customer_id, string $customer_id ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_renewal_order( $renewal_order ) as $subscription ) {
			// The payment only proves the customer for the card it charged.
			$token = $this->get_payment_token( $subscription );
			if ( ! $token || $token->get_token() !== $payment_method_id
				|| $subscription->get_meta( WC_Payments_Order_Service::CUSTOMER_ID_META_KEY, true ) !== $stale_customer_id ) {
				continue;
			}
			$subscription->update_meta_data( WC_Payments_Order_Service::CUSTOMER_ID_META_KEY, $customer_id );
			$subscription->save_meta_data();
		}
	}

	/**
	 * Propagate the order's payment method and title to any subscriptions created from it.
	 *
	 * When an order flows through Express Checkout (Amazon Pay in particular), the subscription
	 * is created before Stripe has confirmed the payment method, so the subscription inherits
	 * the default card gateway/title. Once the real payment method is known (in
	 * `set_payment_method_title_for_order()`), we sync it to the subscription so the
	 * "My Subscriptions" view and future renewals use the right one.
	 *
	 * @param \WC_Order $order The parent order whose payment method has just been finalised.
	 */
	private function sync_payment_method_to_subscriptions( $order ) {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$subscriptions = wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'parent' ] );
		if ( empty( $subscriptions ) ) {
			return;
		}

		$payment_method       = $order->get_payment_method();
		$payment_method_title = $order->get_payment_method_title();

		foreach ( $subscriptions as $subscription ) {
			if ( $subscription->get_payment_method() === $payment_method
				&& $subscription->get_payment_method_title() === $payment_method_title ) {
				continue;
			}
			$subscription->set_payment_method( $payment_method );
			$subscription->set_payment_method_title( $payment_method_title );
			$subscription->save();
		}
	}

	/**
	 * When a customer changes the payment method for a subscription order, updates the
	 * payment method via WC_Subscriptions_Change_Payment_Gateway and adds a notice.
	 *
	 * @param WC_Order $order The order whose payment method was changed.
	 */
	public function maybe_update_subscription_payment_method( WC_Order $order ) {
		if ( ! class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
			return;
		}

		$payment_token = $this->get_payment_token( $order );
		WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $order, $payment_token->get_gateway_id() );
		$notice = __( 'Payment method updated.', 'woocommerce-payments' );

		if ( WC_Subscriptions_Change_Payment_Gateway::will_subscription_update_all_payment_methods( $order ) && WC_Subscriptions_Change_Payment_Gateway::update_all_payment_methods_from_subscription( $order, $payment_token->get_gateway_id() ) ) {
			$notice = __( 'Payment method updated for all your current subscriptions.', 'woocommerce-payments' );
		}

		wc_add_notice( $notice );
	}
}
