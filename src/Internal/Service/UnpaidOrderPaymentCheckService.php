<?php
/**
 * Class UnpaidOrderPaymentCheckService
 *
 * @package WooCommerce\Payments
 */

declare( strict_types=1 );

namespace WCPay\Internal\Service;

use Exception;
use Throwable;
use WC_Order;
use WC_Payment_Gateway_WCPay;
use WC_Payments_API_Payment_Intention;
use WC_Payments_Order_Service;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Order_Status;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Logger;

/**
 * Checks the payment of an unpaid order before WooCommerce cancels the order because its stock hold ran out.
 *
 * The store can miss that a payment went through: the shopper closes the tab after 3DS, and the event from the
 * server doesn't arrive in time.
 */
class UnpaidOrderPaymentCheckService {
	/**
	 * Gateway, which saves the payment methods of subscriptions.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $gateway;

	/**
	 * Order service.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Whether a check failed for a temporary reason. A request can take over a minute to fail, so the remaining
	 * orders of the run are kept without asking.
	 *
	 * @var bool
	 */
	private $is_server_unavailable = false;

	/**
	 * UnpaidOrderPaymentCheckService constructor.
	 *
	 * @param WC_Payment_Gateway_WCPay  $gateway       Gateway.
	 * @param WC_Payments_Order_Service $order_service Order service.
	 * @param Logger                    $logger        Logger.
	 */
	public function __construct( WC_Payment_Gateway_WCPay $gateway, WC_Payments_Order_Service $order_service, Logger $logger ) {
		$this->gateway       = $gateway;
		$this->order_service = $order_service;
		$this->logger        = $logger;
	}

	/**
	 * Registers hooks.
	 */
	public function init_hooks(): void {
		// Late, so that no request is sent for an order that another callback keeps.
		add_filter( 'woocommerce_cancel_unpaid_order', [ $this, 'keep_order_with_payment' ], 100, 2 );
	}

	/**
	 * Keeps an unpaid order from being cancelled when its payment went through, and records that payment.
	 *
	 * @internal
	 *
	 * @param mixed $cancel Whether WooCommerce cancels the order.
	 * @param mixed $order  The unpaid order.
	 *
	 * @return mixed
	 */
	public function keep_order_with_payment( $cancel, $order ) {
		if ( ! $cancel || ! $order instanceof WC_Order || 0 !== strpos( $order->get_payment_method(), WC_Payment_Gateway_WCPay::GATEWAY_ID ) ) {
			return $cancel;
		}

		$intent_id = $this->order_service->get_intent_id_for_order( $order );
		if ( 0 !== strpos( $intent_id, 'pi_' ) ) {
			return $cancel;
		}

		if ( $this->is_server_unavailable ) {
			return false;
		}

		// Someone put an order that this payment completed back to pending. Nothing is left to record.
		if ( $this->order_service->is_order_completed_by_intent( $order, $intent_id ) ) {
			return false;
		}

		try {
			$request = Get_Intention::create( $intent_id );
			$request->set_hook_args( $order );
			/** @var WC_Payments_API_Payment_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
			$intent = $request->send();
		} catch ( Throwable $e ) {
			// Anything uncaught would stop WooCommerce from handling the other orders.
			$this->logger->error( 'Could not check the payment of unpaid order ' . $order->get_id() . ': ' . $e->getMessage() );
			if ( ! $this->is_temporary( $e ) ) {
				return $cancel;
			}

			$this->is_server_unavailable = true;

			return false;
		}

		if ( ! $intent->is_authorized() || ! $this->order_service->is_intent_created_for_order( $intent, $order ) ) {
			return $cancel;
		}

		if ( Intent_Status::PROCESSING !== $intent->get_status() ) {
			$this->record_payment( $order, $intent );
		}

		return false;
	}

	/**
	 * Records a payment on its order, as its event would have.
	 *
	 * @param WC_Order                          $order  The unpaid order.
	 * @param WC_Payments_API_Payment_Intention $intent The succeeded or authorized payment.
	 */
	private function record_payment( WC_Order $order, WC_Payments_API_Payment_Intention $intent ): void {
		try {
			$this->order_service->attach_intent_info_to_order( $order, $intent );
			$this->order_service->attach_transaction_fee_to_order( $order, $intent->get_charge() );
			$this->save_payment_method_for_subscription( $order, $intent );
			$this->order_service->update_order_status_from_intent( $order, $intent );

			// Another request can be recording the payment, which leaves the order as it is here.
			if ( $order->has_status( Order_Status::PENDING ) ) {
				return;
			}

			$order->add_order_note(
				Intent_Status::SUCCEEDED === $intent->get_status()
					? __( 'This order was about to be cancelled as unpaid, but WooPayments found that its payment had succeeded. The store had not received the notification about it.', 'woocommerce-payments' )
					: __( 'This order was about to be cancelled as unpaid, but WooPayments found that its payment had been authorized. The store had not received the notification about it.', 'woocommerce-payments' )
			);
		} catch ( Throwable $e ) {
			$this->logger->error( 'Could not record the payment of unpaid order ' . $order->get_id() . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Saves the payment method of an order with a subscription, which renewals charge.
	 *
	 * Runs before the order is paid: the payment's event leaves the payment methods of paid orders alone.
	 *
	 * @param WC_Order                          $order  The unpaid order.
	 * @param WC_Payments_API_Payment_Intention $intent The order's payment.
	 */
	private function save_payment_method_for_subscription( WC_Order $order, WC_Payments_API_Payment_Intention $intent ): void {
		if ( ! $this->gateway->is_payment_recurring( $order->get_id() ) ) {
			return;
		}

		try {
			$this->gateway->ensure_payment_method_token_for_order( $order, $intent->get_payment_method_id(), $order->get_user() );
		} catch ( Exception $e ) {
			$this->logger->error( 'Could not save the payment method of order ' . $order->get_id() . ': ' . $e->getMessage() );
			$order->add_order_note( __( 'Unable to save payment method for subscription. Please try again or use a different payment method.', 'woocommerce-payments' ) );
		}
	}

	/**
	 * Whether asking again later can give an answer. If not, keeping the order would hold its stock forever.
	 *
	 * @param Throwable $e What the request failed with.
	 *
	 * @return bool
	 */
	private function is_temporary( Throwable $e ): bool {
		$http_code = $e instanceof API_Exception ? $e->get_http_code() : 0;

		// Only a refusal is an answer. 409 also means that the store is not connected at the moment.
		return $http_code < 400 || $http_code >= 500 || in_array( $http_code, [ 408, 409, 429 ], true );
	}
}
