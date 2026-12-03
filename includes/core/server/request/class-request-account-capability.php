<?php
/**
 * Class file for WCPay\Core\Server\Request\Request_Account_Capability.
 *
 * @package WooCommerce Payments
 */

namespace WCPay\Core\Server\Request;

use WCPay\Core\Server\Request;
use WC_Payments_API_Client;

/**
 * Request class for requesting a Stripe capability (e.g. `card_payments`) on the connected account.
 * Expected response is an array containing the resulting capability `status`.
 */
class Request_Account_Capability extends Request {
	const REQUIRED_PARAMS = [
		'capability_id',
		'requested',
	];

	/**
	 * The capabilities endpoint takes `requested` as a real boolean, as the API client always sent it.
	 */
	const JSON_BOOLEAN_PARAMS = [
		'requested',
	];

	/**
	 * Specifies the WordPress hook name that will be triggered upon calling the send() method.
	 *
	 * @var string
	 */
	protected $hook = 'wcpay_request_account_capability';

	/**
	 * Returns the request's API.
	 *
	 * @return string
	 */
	public function get_api(): string {
		return WC_Payments_API_Client::CAPABILITIES_API;
	}

	/**
	 * Returns the request's HTTP method.
	 */
	public function get_method(): string {
		return 'POST';
	}

	/**
	 * Signs the request with the Jetpack connection owner token, matching the settings-page capability request.
	 *
	 * @return bool
	 */
	public function should_use_user_token(): bool {
		return true;
	}

	/**
	 * Sets the Stripe capability ID, e.g. `card_payments`.
	 *
	 * @param string $capability_id The capability ID.
	 *
	 * @return void
	 */
	public function set_capability_id( string $capability_id ) {
		$this->set_param( 'capability_id', $capability_id );
	}

	/**
	 * Sets whether the capability should be requested.
	 *
	 * @param bool $requested Whether to request the capability.
	 *
	 * @return void
	 */
	public function set_requested( bool $requested ) {
		$this->set_param( 'requested', $requested );
	}

	/**
	 * Sets the source of the request, used by the server to tell automated requests from merchant ones.
	 *
	 * @param string $source The request source, e.g. `background_request`.
	 *
	 * @return void
	 */
	public function set_source( string $source ) {
		$this->set_param( 'source', $source );
	}
}
