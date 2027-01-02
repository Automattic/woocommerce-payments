<?php
/**
 * Class WC_Payments_Subscription_Change_Payment_Method
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Class handling any WCPay subscription change payment method functionality.
 */
class WC_Payments_Subscription_Change_Payment_Method_Handler {

	/**
	 * Constructor.
	 */
	public function __construct() {
	}

	/**
	 * Registers the hooks for this class.
	 */
	public function init_hooks() {
		// Not gated on the Stripe Billing setting: subscriptions already linked to Stripe Billing stay linked when it's off. The callbacks only act on those subscriptions and on orders with a Stripe Billing invoice.
		if ( ! class_exists( 'WC_Subscription' ) ) {
			return;
		}

		// Add an "Update card" action to all WCPay billing subscriptions with a failed renewal order.
		add_filter( 'wcs_view_subscription_actions', [ $this, 'update_subscription_change_payment_button' ], 15, 2 );
		add_filter( 'woocommerce_can_subscription_be_updated_to_new-payment-method', [ $this, 'can_update_payment_method' ], 15, 2 );

		// Override the pay for order link on the order to redirect to a change payment method page.
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'update_order_pay_button' ], 15, 2 );

		// Filter elements/messaging on the "Change payment method" page to reflect updating a WCPay billing card.
		add_filter( 'woocommerce_subscriptions_change_payment_method_page_title', [ $this, 'change_payment_method_page_title' ], 10, 2 );
		add_filter( 'woocommerce_subscriptions_change_payment_method_page_notice_message', [ $this, 'change_payment_method_page_notice' ], 10, 2 );

		// Fallback to redirecting all pay for order pages for WCPay billing invoices to the update card page.
		add_action( 'template_redirect', [ $this, 'redirect_pay_for_order_to_update_payment_method' ] );

		// The pay for order form, the Store API and the classic checkout take payments without loading that page, so check them where they are submitted, before other callbacks change the order.
		add_action( 'woocommerce_before_pay_action', [ $this, 'redirect_pay_action_to_update_payment_method' ], 1 );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'reject_store_api_order_payment_for_billing_invoice' ], 1, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'reject_store_api_payment_for_billing_invoice' ], 1, 2 );
		add_action( 'woocommerce_checkout_process', [ $this, 'reject_classic_checkout_payment_for_billing_invoice' ] );

		add_filter( 'woocommerce_change_payment_button_text', [ $this, 'change_payment_method_form_submit_text' ] );
	}

	/**
	 * Replaces the default change payment method action for WC Pay subscriptions when the subscription needs a new payment method after a failed attempt.
	 *
	 * @param array           $actions The My Account > View Subscription actions.
	 * @param WC_Subscription $subscription The subscription object.
	 *
	 * @return array The subscription actions.
	 */
	public function update_subscription_change_payment_button( $actions, $subscription ) {
		// Others can view the subscription too, such as a gift recipient, but only its owner can update the payment method.
		if ( $this->does_subscription_need_payment_updated( $subscription ) && $this->current_user_can_update_payment_method( $subscription ) ) {
			// Override any existing button on $actions['change_payment_method'] to show "Update Card" button.
			$actions['change_payment_method'] = [
				'url'  => $this->get_subscription_update_payment_url( $subscription ),
				'name' => __( 'Update payment method', 'woocommerce-payments' ),
			];
		}

		return $actions;
	}

	/**
	 * Updates the 'Pay' link displayed on the My Account > Orders or from a subscriptions related orders table, to make sure customers are directed to update their card.
	 *
	 * @param array    $actions Order actions.
	 * @param WC_Order $order   The WC Order object.
	 *
	 * @return array The order actions.
	 */
	public function update_order_pay_button( $actions, $order ) {
		// If the order isn't payable, there's nothing to update.
		if ( ! isset( $actions['pay'] ) || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return $actions;
		}

		// If there isn't an invoice linked to this order, there's nothing to update.
		if ( ! WC_Payments_Invoice_Service::get_order_invoice_id( $order ) ) {
			return $actions;
		}

		$subscriptions = wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] );
		$subscription  = ! empty( $subscriptions ) ? array_pop( $subscriptions ) : null;

		// If we couldn't locate the subscription, we can assume this is a WCPay subscription by the fact the order has an invoice ID.
		// As a failsafe remove the 'pay' action for this order as that's not the accepted flow for WCPay subscriptions.
		if ( ! $subscription ) {
			unset( $actions['pay'] );
			return $actions;
		}

		// Only alter the pay action if the subscription needs a new payment method.
		if ( ! $this->does_subscription_need_payment_updated( $subscription ) ) {
			return $actions;
		}

		if ( $this->current_user_can_update_payment_method( $subscription ) ) {
			$actions['pay']['url'] = $this->get_subscription_update_payment_url( $subscription );
		} else {
			// Others can see the order too, such as a gift recipient, but only the subscription's owner can update the payment method.
			unset( $actions['pay'] );
		}

		return $actions;
	}

	/**
	 * Filters subscription `can_be_updated_to( 'new-payment-method' )` calls to allow customers to update their subscription's payment method.
	 *
	 * @param mixed           $can_update   Whether the subscription's payment method can be updated. Other callbacks may return any type.
	 * @param WC_Subscription $subscription The WC Subscription object.
	 *
	 * @return mixed True when the subscription needs a new payment method, otherwise the value passed in.
	 */
	public function can_update_payment_method( $can_update, WC_Subscription $subscription ) {
		return $this->does_subscription_need_payment_updated( $subscription ) ? true : $can_update;
	}

	/**
	 * Redirects customers to update their payment method rather than pay for a WC Pay Subscription's failed order.
	 */
	public function redirect_pay_for_order_to_update_payment_method() {
		global $wp;

		// Note: There is no nonce verification for the "pay for order" action - the URL is long living.
		if ( ! isset( $_GET['pay_for_order'], $_GET['key'] ) || ! empty( $_GET['change_payment_method'] ) || ( ! isset( $_GET['order_id'] ) && ! isset( $wp->query_vars['order-pay'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		$order_id  = ( isset( $wp->query_vars['order-pay'] ) ) ? absint( $wp->query_vars['order-pay'] ) : absint( $_GET['order_id'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order_key = wc_clean( wp_unslash( $_GET['key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order     = wc_get_order( $order_id );

		if ( ! $order || ! is_string( $order_key ) || ! hash_equals( $order->get_order_key(), $order_key ) || ! current_user_can( 'pay_for_order', $order->get_id() ) ) {
			return;
		}

		// Check if the order is linked to a billing invoice.
		$invoice_id = WC_Payments_Invoice_Service::get_order_invoice_id( $order );

		if ( $invoice_id ) {
			$subscriptions = wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] );

			if ( ! empty( $subscriptions ) ) {
				$subscription = array_pop( $subscriptions );

				if ( $subscription && current_user_can( 'edit_shop_subscription_payment_method', $subscription->get_id() ) && $this->does_subscription_need_payment_updated( $subscription ) ) {
					wp_safe_redirect( $this->get_subscription_update_payment_url( $subscription ) );
					exit;
				}
			}
		}
	}

	/**
	 * Stops pay for order form submissions for WCPay billing invoice orders, which are paid by retrying their invoice
	 * once the subscription has a working payment method. A signed-in user who can update the payment method of the
	 * subscription waiting on this order's invoice is sent to its update card page; any other submission is sent to
	 * My Account with an error.
	 *
	 * @param mixed $order The order being paid.
	 */
	public function redirect_pay_action_to_update_payment_method( $order ) {
		$subscriptions = $this->get_subscriptions_needing_payment_update_for_order( $order );

		if ( ! $subscriptions ) {
			return;
		}

		$invoice_id = WC_Payments_Invoice_Service::get_order_invoice_id( $order );

		foreach ( $subscriptions as $subscription ) {
			if ( WC_Payments_Invoice_Service::get_pending_invoice_id( $subscription ) === $invoice_id && $this->current_user_can_update_payment_method( $subscription ) ) {
				wp_safe_redirect( $this->get_subscription_update_payment_url( $subscription ) );
				exit;
			}
		}

		wc_add_notice( __( 'This order cannot be paid for here.', 'woocommerce-payments' ), 'error' );
		wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	/**
	 * Refuses Store API payments for WCPay billing invoice orders, which are paid by retrying their invoice once the
	 * subscription has a working payment method.
	 *
	 * @param mixed $order   The order being paid.
	 * @param mixed $request The Store API request.
	 *
	 * @throws RouteException When the order is paid by retrying its invoice.
	 */
	public function reject_store_api_payment_for_billing_invoice( $order, $request = null ) {
		// Checkout block updates (PUT and PATCH) only save the draft order; the payment is submitted with POST.
		if ( ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}

		$this->maybe_reject_store_api_payment_for_billing_invoice( $order );
	}

	/**
	 * Refuses Store API payments for an existing WCPay billing invoice order before the request changes it. The order
	 * payment route (`/checkout/{id}`) saves the request's addresses on the order right after this action, before
	 * `woocommerce_store_api_checkout_update_order_from_request` fires.
	 *
	 * @param mixed $customer The customer being updated (unused).
	 * @param mixed $request  The Store API request.
	 *
	 * @throws RouteException When the order is paid by retrying its invoice.
	 */
	public function reject_store_api_order_payment_for_billing_invoice( $customer, $request = null ) {
		if ( ! $request instanceof WP_REST_Request || 'POST' !== $request->get_method() ) {
			return;
		}

		// Only the order payment route names an order, in its path. The cart checkout route is checked once its order is known.
		$url_params = $request->get_url_params();
		$order_id   = isset( $url_params['id'] ) ? absint( $url_params['id'] ) : 0;
		if ( ! $order_id ) {
			return;
		}

		$this->maybe_reject_store_api_payment_for_billing_invoice( wc_get_order( $order_id ) );
	}

	/**
	 * Refuses a classic checkout submission when the cart holds the renewal of a WCPay billing invoice order, which is
	 * paid by retrying its invoice once the subscription has a working payment method. WooCommerce stops at the error
	 * notice, before it changes the order or takes a payment.
	 */
	public function reject_classic_checkout_payment_for_billing_invoice() {
		if ( ! function_exists( 'wcs_cart_contains_renewal' ) ) {
			return;
		}

		$cart_item = wcs_cart_contains_renewal();
		$order_id  = absint( $cart_item['subscription_renewal']['renewal_order_id'] ?? 0 );

		if ( $order_id && $this->get_subscriptions_needing_payment_update_for_order( wc_get_order( $order_id ) ) ) {
			wc_add_notice( $this->get_renewal_not_payable_message(), 'error' );
		}
	}

	/**
	 * Modifies the change payment method page title (and page breadcrumbs) when updating card details for WC Pay subscriptions.
	 *
	 * @param mixed           $title        The default page title. Other callbacks may return any type.
	 * @param WC_Subscription $subscription The WC Subscription object.
	 *
	 * @return mixed The page title.
	 */
	public function change_payment_method_page_title( $title, WC_Subscription $subscription ) {
		// The title and breadcrumb show before subscriptions core checks who is asking, so only tell the subscription's owner that the renewal failed.
		if ( $this->current_user_can_update_payment_method( $subscription ) && $this->does_subscription_need_payment_updated( $subscription ) ) {
			$title = __( 'Update payment details', 'woocommerce-payments' );
		}

		return $title;
	}

	/**
	 * Modifies the message shown on the change payment method page.
	 *
	 * @param mixed           $message      The default customer notice shown on the change payment method page. Other callbacks may return any type.
	 * @param WC_Subscription $subscription The Subscription.
	 *
	 * @return mixed The customer notice shown on the change payment method page.
	 */
	public function change_payment_method_page_notice( $message, WC_Subscription $subscription ) {
		if ( $this->does_subscription_need_payment_updated( $subscription ) ) {
			$message = __( "Your subscription's last renewal failed payment. Please update your payment details so we can reattempt payment.", 'woocommerce-payments' );
		}

		return $message;
	}

	/**
	 * Checks if a subscription needs to update it's WCPay payment method.
	 *
	 * @param WC_Subscription $subscription The WC Subscription object.
	 * @return bool Whether the subscription's last order failed and needs a new updated payment method.
	 */
	private function does_subscription_need_payment_updated( $subscription ) {
		// We're only interested in WC Pay subscriptions that are on hold due to a failed payment.
		if ( ! is_a( $subscription, 'WC_Subscription' ) || ! $subscription->has_status( 'on-hold' ) || ! WC_Payments_Subscription_Service::is_wcpay_subscription( $subscription ) ) {
			return false;
		}

		$last_order = $subscription->get_last_order( 'all', 'any' );

		return $last_order && $last_order->has_status( 'failed' ) && WC_Payments_Invoice_Service::get_pending_invoice_id( $subscription );
	}

	/**
	 * Checks if the current user can update the subscription's payment method. Only a signed-in user can.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @return bool Whether the current user can update the payment method.
	 */
	private function current_user_can_update_payment_method( WC_Subscription $subscription ): bool {
		return is_user_logged_in() && current_user_can( 'edit_shop_subscription_payment_method', $subscription->get_id() );
	}

	/**
	 * Gets the subscriptions of a WCPay billing invoice order that wait for a new payment method before it can be paid.
	 *
	 * @param mixed $order The order being paid.
	 * @return WC_Subscription[] The subscriptions, or none when the order is paid like any other order.
	 */
	private function get_subscriptions_needing_payment_update_for_order( $order ): array {
		if ( ! $order instanceof WC_Order || ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return [];
		}

		if ( ! WC_Payments_Invoice_Service::get_order_invoice_id( $order ) ) {
			return [];
		}

		return array_filter(
			wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'any' ] ),
			function ( $subscription ) {
				return $this->does_subscription_need_payment_updated( $subscription );
			}
		);
	}

	/**
	 * Refuses a Store API payment for a WCPay billing invoice order whose subscription waits for a new payment method.
	 *
	 * @param mixed $order The order being paid.
	 *
	 * @throws RouteException When the order is paid by retrying its invoice.
	 */
	private function maybe_reject_store_api_payment_for_billing_invoice( $order ) {
		if ( ! $this->get_subscriptions_needing_payment_update_for_order( $order ) ) {
			return;
		}

		throw new RouteException(
			'wcpay_subscription_payment_method_update_required',
			$this->get_renewal_not_payable_message(),
			400
		);
	}

	/**
	 * Gets the message for a renewal that the checkout can't take a payment for.
	 *
	 * @return string The message.
	 */
	private function get_renewal_not_payable_message(): string {
		return __( 'This renewal can\'t be paid here. Update your subscription\'s payment details in My Account, or contact the store.', 'woocommerce-payments' );
	}

	/**
	 * Generates the URL for the WC Pay Subscription's update payment method screen.
	 *
	 * @param WC_Subscription $subscription The WC Subscription object.
	 * @return string The update payment method
	 */
	private function get_subscription_update_payment_url( $subscription ) {
		return add_query_arg( // nosemgrep: audit.php.wp.security.xss.query-arg -- no user input is used in this URL.
			[
				'change_payment_method' => $subscription->get_id(),
				'_wpnonce'              => wp_create_nonce(),
			],
			$subscription->get_checkout_payment_url()
		);
	}

	/**
	 * Modifies the change payment method form submit button to include language about retrying payment if there's a failed order.
	 *
	 * @param string $button_text The change subscription payment method button text.
	 * @return string The change subscription payment method button text.
	 */
	public function change_payment_method_form_submit_text( $button_text ) {

		if ( isset( $_GET['change_payment_method'] ) && function_exists( 'wcs_get_subscription' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$subscription = wcs_get_subscription( wc_clean( wp_unslash( $_GET['change_payment_method'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification

			if ( $subscription && $this->does_subscription_need_payment_updated( $subscription ) ) {
				$button_text = __( 'Update and retry payment', 'woocommerce-payments' );
			}
		}

		return $button_text;
	}
}
