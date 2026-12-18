<?php
/**
 * Class StripeBillingOrderPaymentGuardService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use WC_Order;
use WCPay\Internal\Proxy\LegacyProxy;

/**
 * Stops customers from paying orders linked to a Stripe Billing invoice on the store while no subscriptions engine runs.
 *
 * Stripe Billing collects these invoices itself and retries failed ones. With a subscriptions engine, a customer who
 * opens such an order to pay it is sent to update their payment method instead, which settles the invoice at Stripe.
 * Without one, WooCommerce would let the customer pay the order directly, and Stripe could still collect the same
 * invoice afterwards.
 *
 * Only the customer payment entry points are closed. On a request for the order-pay endpoint, which serves both the
 * page and its form submission whichever page it is attached to, the order it names reports that it needs no
 * payment, so WooCommerce neither shows the form nor reaches the gateway. The Store API order payment route is
 * refused for such orders once matched and authorized, and My Account hides their Pay action. Everywhere else, for
 * example a store manager marking the order paid through the REST API, nothing changes.
 */
class StripeBillingOrderPaymentGuardService {
	/**
	 * Store API route class that pays an existing order.
	 */
	const STORE_API_ORDER_PAYMENT_ROUTE = 'Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder';

	/**
	 * The legacy proxy, for symbols defined outside `src`.
	 *
	 * @var LegacyProxy
	 */
	private $legacy_proxy;

	/**
	 * The order this request's order-pay endpoint names, or 0.
	 *
	 * @var int
	 */
	private $order_pay_id = 0;

	/**
	 * Class constructor.
	 *
	 * @param LegacyProxy $legacy_proxy Legacy proxy.
	 */
	public function __construct( LegacyProxy $legacy_proxy ) {
		$this->legacy_proxy = $legacy_proxy;
	}

	/**
	 * Registers the hooks this service needs.
	 *
	 * @return void
	 */
	public function init_hooks() {
		// Before WC_Form_Handler::pay_action(), which handles the order-pay form on `wp` at priority 20.
		add_action( 'wp', [ $this, 'detect_order_pay_request' ], 19 );
		add_filter( 'rest_dispatch_request', [ $this, 'refuse_store_api_order_payment' ], 10, 4 );
		add_filter( 'woocommerce_order_needs_payment', [ $this, 'filter_needs_payment' ], 10, 2 );
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'remove_pay_action' ], 20, 2 );
		add_action( 'before_woocommerce_pay', [ $this, 'maybe_explain_on_order_pay' ] );
	}

	/**
	 * Records the order named by the order-pay endpoint, as WC_Form_Handler::pay_action() and the order-pay page read
	 * it: from the `order-pay` query variable, on whichever page the endpoint is attached to.
	 *
	 * @return void
	 */
	public function detect_order_pay_request() {
		$wp = $this->legacy_proxy->has_global( 'wp' ) ? $this->legacy_proxy->get_global( 'wp' ) : null;
		if ( is_object( $wp ) && isset( $wp->query_vars['order-pay'] ) ) {
			$this->order_pay_id = absint( $wp->query_vars['order-pay'] );
		}
	}

	/**
	 * Refuses a Store API payment of such an order, once the route is matched and authorized.
	 *
	 * @param mixed $result  Dispatch result so far; anything other than null means another callback answered.
	 * @param mixed $request The request.
	 * @param mixed $route   The matched route.
	 * @param mixed $handler The matched handler.
	 *
	 * @return mixed
	 */
	public function refuse_store_api_order_payment( $result, $request, $route, $handler ) {
		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( null !== $result || ! $request instanceof \WP_REST_Request || ! is_array( $callback ) || ! is_a( $callback[0] ?? null, self::STORE_API_ORDER_PAYMENT_ROUTE ) ) {
			return $result;
		}

		$order = wc_get_order( absint( $request->get_param( 'id' ) ) );
		if ( ! $order instanceof WC_Order || ! $this->is_blocked( $order ) ) {
			return $result;
		}

		return new \WP_Error( 'wcpay_stripe_billing_invoice_order', $this->get_explanation(), [ 'status' => 400 ] );
	}

	/**
	 * On the order-pay endpoint, reports that the order it names needs no payment when it is linked to a Stripe
	 * Billing invoice. The order-pay page and WC_Form_Handler::pay_action() both stop there.
	 *
	 * @param mixed $needs_payment Whether the order needs payment.
	 * @param mixed $order         The order.
	 *
	 * @return mixed
	 */
	public function filter_needs_payment( $needs_payment, $order ) {
		if ( $needs_payment && $order instanceof WC_Order && $this->order_pay_id && $order->get_id() === $this->order_pay_id && $this->is_blocked( $order ) ) {
			return false;
		}

		return $needs_payment;
	}

	/**
	 * Removes the Pay action from such orders in My Account.
	 *
	 * @param mixed $actions Order actions.
	 * @param mixed $order   The order.
	 *
	 * @return mixed
	 */
	public function remove_pay_action( $actions, $order ) {
		if ( is_array( $actions ) && isset( $actions['pay'] ) && $order instanceof WC_Order && $this->is_blocked( $order ) ) {
			unset( $actions['pay'] );
		}

		return $actions;
	}

	/**
	 * Explains on the order-pay page why the order cannot be paid there.
	 *
	 * The order is the one detect_order_pay_request() recorded on `wp`, before the page renders. Only for the logged-in
	 * customer who owns the order, and only when the order would otherwise be payable.
	 * Guest orders get WooCommerce's own flow and notice instead, since WooCommerce asks guests to verify their email
	 * address before it shows them more of the order. WooCommerce then adds its own notice that the order cannot be
	 * paid for.
	 *
	 * @return void
	 */
	public function maybe_explain_on_order_pay() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only; the order key authorizes viewing the order.
		if ( ! isset( $_GET['pay_for_order'], $_GET['key'] ) || ! is_string( $_GET['key'] ) ) {
			return;
		}
		$order_key = wc_clean( wp_unslash( $_GET['key'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = $this->order_pay_id ? wc_get_order( $this->order_pay_id ) : false;

		if ( ! $order instanceof WC_Order || ! hash_equals( $order->get_order_key(), (string) $order_key ) ) {
			return;
		}

		$customer_id = (int) $order->get_customer_id();
		if ( ! $customer_id || get_current_user_id() !== $customer_id ) {
			return;
		}

		if ( ! $this->is_blocked( $order ) || ! $this->needs_payment_without_veto( $order ) ) {
			return;
		}

		wc_print_notice( $this->get_explanation(), 'notice' );
	}

	/**
	 * Whether an order is linked to a Stripe Billing invoice while no subscriptions engine runs.
	 *
	 * The engine check matches BundledSubscriptionsStateService::get_engine(): an autoloadable class is not a running
	 * engine, the subscriptions API is. Where an engine runs, its own flows handle these orders as before.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return bool
	 */
	public function is_blocked( WC_Order $order ): bool {
		if ( $this->legacy_proxy->call_function( 'function_exists', 'wcs_get_subscriptions' ) ) {
			return false;
		}

		return '' !== (string) $order->get_meta( \WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, true );
	}

	/**
	 * What the customer is told when such an order cannot be paid.
	 *
	 * @return string
	 */
	private function get_explanation(): string {
		return __( 'This subscription renewal is billed automatically, so it cannot be paid on this page. Please contact us if you need help with it.', 'woocommerce-payments' );
	}

	/**
	 * Whether the order would need payment if this service did not step in.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return bool
	 */
	private function needs_payment_without_veto( WC_Order $order ): bool {
		$order_pay_id       = $this->order_pay_id;
		$this->order_pay_id = 0;
		try {
			return $order->needs_payment();
		} finally {
			$this->order_pay_id = $order_pay_id;
		}
	}
}
