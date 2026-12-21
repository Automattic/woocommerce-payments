<?php
/**
 * Class file for WCPay\Core\Server\Request\List_Transactions_Without_Order_Info.
 *
 * @package WooCommerce Payments
 */

namespace WCPay\Core\Server\Request;

use WCPay\Core\Server\Response;

/**
 * Request class for listing transactions as the platform returns them.
 *
 * List_Transactions adds each transaction's order through a `_charge_id` meta query, which on
 * posts storage reads the charge ID of every order. Each row already carries the platform's
 * `order_id` and `charge_id`, so callers that need no more than those use this class.
 *
 * @since 11.4.0
 */
class List_Transactions_Without_Order_Info extends List_Transactions {

	/**
	 * Specifies the WordPress hook name that will be triggered upon calling the send() method.
	 *
	 * @var string
	 */
	protected $hook = 'wcpay_list_transactions_without_order_info_request';

	/**
	 * Returns the response without looking up local orders.
	 *
	 * @param array $response Response from the server.
	 * @return Response
	 */
	public function format_response( $response ) {
		return new Response( $response );
	}
}
