<?php
/**
 * Class WC_Payments_Subscriptions_Core_Payment_Guard
 *
 * @package WooCommerce\Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Keeps a subscription from being paid for directly, as if it were an order, when WooPayments loads its bundled
 * subscriptions-core. A subscription is paid through its parent and renewal orders. WooCommerce Subscriptions applies
 * the same rule in its own copy; the bundled copy comes from an archived package, so it lives here.
 */
class WC_Payments_Subscriptions_Core_Payment_Guard {

	/**
	 * The bundled core's change payment form handler, as it registers it on `wp_loaded`.
	 */
	const CHANGE_PAYMENT_HANDLER = 'WC_Subscriptions_Change_Payment_Gateway::change_payment_method_via_pay_shortcode';

	/**
	 * Registers the hooks. Call it right after the bundled subscriptions-core is loaded.
	 *
	 * @return void
	 */
	public function init_hooks() {
		// Runs right before the change payment form's handler.
		add_action( 'wp_loaded', [ $this, 'refuse_invalid_change_payment_request' ], 19 );
		// Runs before WooCommerce's cancel order handler and the subscription status change handler.
		add_action( 'wp_loaded', [ $this, 'ignore_change_payment_flag_on_status_change' ], 19 );

		add_filter( 'woocommerce_subscription_needs_payment', [ $this, 'refuse_order_pay_form_for_subscription' ], 100, 2 );
		add_filter( 'rest_dispatch_request', [ $this, 'refuse_store_api_order_payment_for_subscription' ], 10, 4 );
	}

	/**
	 * Stops the change payment form's handler for a request the form wouldn't send.
	 *
	 * A real submission comes with the subscription's key, from someone allowed to change its payment method. The form
	 * posts back to its own URL, so it also names the subscription in its `change_payment_method` query arg. The
	 * subscription must be one whose payment method can change, and the gateway one the form offers. These are the
	 * checks WooCommerce Subscriptions makes in its own copy of the handler.
	 *
	 * @return void
	 */
	public function refuse_invalid_change_payment_request() {
		// phpcs:disable WordPress.Security.NonceVerification -- The nonce is checked below, as the handler checks it.
		if ( ! isset( $_POST['_wcsnonce'] ) || ! wp_verify_nonce( wc_clean( wp_unslash( $_POST['_wcsnonce'] ) ), 'wcs_change_payment_method' ) ) {
			// The handler ignores this request too.
			return;
		}

		$subscription_id = isset( $_POST['woocommerce_change_payment'] ) && is_scalar( $_POST['woocommerce_change_payment'] ) ? absint( wp_unslash( $_POST['woocommerce_change_payment'] ) ) : 0;
		$subscription    = $subscription_id ? wcs_get_subscription( $subscription_id ) : false;
		// sanitize_text_field() returns '' for an array, which hash_equals() then rejects.
		$order_key    = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$requested_id = isset( $_GET['change_payment_method'] ) && is_scalar( $_GET['change_payment_method'] ) ? absint( wp_unslash( $_GET['change_payment_method'] ) ) : 0;
		$gateway_id   = isset( $_POST['payment_method'] ) ? wc_clean( wp_unslash( $_POST['payment_method'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification

		if ( ! $subscription instanceof WC_Subscription ) {
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
			$this->add_error_notice( __( 'There was an unexpected problem with your request. Please try again.', 'woocommerce-payments' ) );
			return;
		}

		// Only someone with the subscription's key learns anything more about it.
		if ( ! hash_equals( $subscription->get_order_key(), $order_key ) ) {
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
			return;
		}

		// The key also reaches people who may not change the payment method, such as through download links. The
		// capability is granted to the subscription's customer, user 0 for a guest subscription.
		if ( ! current_user_can( 'edit_shop_subscription_payment_method', $subscription->get_id() ) ) {
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
			$this->add_error_notice( __( 'That doesn\'t appear to be one of your subscriptions.', 'woocommerce-payments' ) );
			return;
		}

		if ( $subscription->get_id() !== $requested_id || ! $subscription->can_be_updated_to( 'new-payment-method' ) ) {
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
			$this->add_error_notice( __( 'The payment method cannot be changed for that subscription.', 'woocommerce-payments' ) );
			return;
		}

		// The form only offers the available gateways that let customers change a subscription's payment method. The
		// bundled core already filters the list to those on this request; the support check doesn't rely on that.
		$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();

		if ( ! is_string( $gateway_id ) || ! isset( $available_gateways[ $gateway_id ] ) || ! $available_gateways[ $gateway_id ]->supports( 'subscription_payment_method_change_customer' ) ) {
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
			$this->add_error_notice( __( 'That payment method cannot be used to change the payment method of this subscription.', 'woocommerce-payments' ) );
		}
	}

	/**
	 * Adds an error notice for the customer, when the request can show one.
	 *
	 * Requests like admin-post.php can have a session without WooCommerce's notice functions.
	 *
	 * @param string $message The notice.
	 *
	 * @return void
	 */
	private function add_error_notice( $message ) {
		if ( function_exists( 'wc_add_notice' ) && WC()->session ) {
			wc_add_notice( $message, 'error' );
		}
	}

	/**
	 * Keeps a status change request from being treated as a change payment request.
	 *
	 * The bundled core treats any request with a `change_payment_method` query arg as a change payment request. A request
	 * to change a subscription's status, or to cancel an order, never is one, so their handlers should see the
	 * subscription as it is. WooCommerce Subscriptions makes the same check for subscription status changes in its own
	 * copy. The change payment form never posts to these URLs, so its handler is left out of them too.
	 *
	 * @return void
	 */
	public function ignore_change_payment_flag_on_status_change() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The status change and cancel order handlers check their nonces.
		if ( isset( $_GET['change_subscription_to'] ) || isset( $_GET['cancel_order'] ) ) {
			WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
			remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
		}
	}

	/**
	 * Stops WooCommerce's pay form from processing a subscription.
	 *
	 * WooCommerce only processes its pay form for an order that needs payment, so it then stops before saving a payment
	 * method or calling the gateway. The subscription's own orders (parent and renewals) are paid through their own pay
	 * pages, which this doesn't affect.
	 *
	 * @param bool                 $needs_payment Whether the subscription needs payment.
	 * @param WC_Subscription|null $subscription  The subscription.
	 *
	 * @return bool
	 */
	public function refuse_order_pay_form_for_subscription( $needs_payment, $subscription = null ) {
		global $wp;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Refusing the request needs no nonce.
		if ( ! $needs_payment || ! isset( $_POST['woocommerce_pay'] ) || ! $subscription instanceof WC_Subscription || ! isset( $wp->query_vars['order-pay'] ) ) {
			return $needs_payment;
		}

		return absint( $wp->query_vars['order-pay'] ) === $subscription->get_id() ? false : $needs_payment;
	}

	/**
	 * Refuses the Store API's pay for order route for a subscription.
	 *
	 * That route processes the order it's given as an order-pay request. The refusal runs after the route's permission
	 * check, so only a caller allowed to pay the order learns it's a subscription. The order checked is the one the route
	 * pays: the request's `id` parameter.
	 *
	 * @param mixed           $dispatch_result The dispatch result so far; null to let the route handle the request.
	 * @param WP_REST_Request $request         The request.
	 * @param string          $route           The matched route pattern.
	 * @param array           $handler         The matched route handler.
	 *
	 * @return mixed
	 */
	public function refuse_store_api_order_payment_for_subscription( $dispatch_result = null, $request = null, $route = '', $handler = [] ) {
		$route_object = isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? reset( $handler['callback'] ) : null;

		if ( null !== $dispatch_result || ! $request instanceof WP_REST_Request || ! $route_object instanceof \Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder ) {
			return $dispatch_result;
		}

		// The route only registers POST today. WooCommerce Subscriptions checks it too, so a read the route might gain later
		// isn't refused.
		if ( 'POST' !== $request->get_method() || ! wcs_is_subscription( absint( $request['id'] ) ) ) {
			return $dispatch_result;
		}

		return new WP_Error(
			'wcpay_subscription_not_payable',
			__( 'A subscription cannot be paid for directly.', 'woocommerce-payments' ),
			[ 'status' => 403 ]
		);
	}
}
