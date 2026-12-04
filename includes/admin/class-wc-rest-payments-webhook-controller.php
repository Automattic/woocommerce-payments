<?php
/**
 * Class WC_REST_Payments_Webhook_Controller
 *
 * @package WooCommerce\Payments\Admin
 */

use Automattic\Jetpack\Connection\Rest_Authentication;
use WCPay\Exceptions\Invalid_Webhook_Data_Exception;
use WCPay\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for webhooks.
 */
class WC_REST_Payments_Webhook_Controller extends WC_Payments_REST_Controller {

	/**
	 * Result codes for returning to the WCPay server API. They don't have any special meaning, but can will be logged
	 * and are therefore useful when debugging how we reacted to a webhook.
	 */
	const RESULT_SUCCESS     = 'success';
	const RESULT_BAD_REQUEST = 'bad_request';
	const RESULT_ERROR       = 'error';

	/**
	 * Endpoint path.
	 *
	 * @var string
	 */
	protected $rest_base = 'payments/webhook';

	/**
	 * Webhook Processing Service.
	 *
	 * @var WC_Payments_Webhook_Processing_Service
	 */
	private $webhook_processing_service;

	/**
	 * WC_REST_Payments_Webhook_Controller constructor.
	 *
	 * @param WC_Payments_API_Client                 $api_client                 WC_Payments_API_Client instance.
	 * @param WC_Payments_Webhook_Processing_Service $webhook_processing_service WC_Payments_Webhook_Processing_Service instance.
	 */
	public function __construct(
		WC_Payments_API_Client $api_client,
		WC_Payments_Webhook_Processing_Service $webhook_processing_service
	) {
		parent::__construct( $api_client );
		$this->webhook_processing_service = $webhook_processing_service;
	}

	/**
	 * Configure REST API routes.
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'handle_webhook' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);

		// Last, so it answers after any plugin that refuses logged-out REST requests.
		add_filter( 'rest_authentication_errors', [ $this, 'authenticate_signed_webhook' ], PHP_INT_MAX );
	}

	/**
	 * Report a blog-token signed webhook as authenticated to the REST API.
	 *
	 * The blog token signs as the site, with no user. A plugin that refuses REST requests
	 * from logged-out visitors would refuse the webhook, although Jetpack verified it.
	 *
	 * @since 11.4.0
	 *
	 * @param WP_Error|bool|null $result The authentication result so far.
	 *
	 * @return WP_Error|bool|null True for a webhook request signed with the blog token, the result otherwise.
	 */
	public function authenticate_signed_webhook( $result ) {
		if ( ! is_wp_error( $result ) || ! $this->is_webhook_request() ) {
			return $result;
		}

		return Rest_Authentication::is_signed_with_blog_token() ? true : $result;
	}

	/**
	 * Whether the current REST request is for the webhook route.
	 *
	 * @return bool
	 */
	private function is_webhook_request(): bool {
		$route = $GLOBALS['wp']->query_vars['rest_route'] ?? '';

		return is_string( $route ) && untrailingslashit( $route ) === '/' . $this->namespace . '/' . $this->rest_base;
	}

	/**
	 * Verify the request is signed with the store's Jetpack blog token.
	 *
	 * The WooPayments server delivers webhooks as the site, not as a user, so a user's
	 * capability is not enough here.
	 *
	 * @return bool
	 */
	public function check_permission() {
		/**
		 * Filters whether the current request is signed with the store's blog token.
		 *
		 * For sites that cannot produce a Jetpack signature: PHPUnit, local development,
		 * and WordPress.com sites with no Jetpack connection, which authenticate webhooks
		 * another way. Those sites depend on this filter in production: removing it makes
		 * WooPayments refuse their webhooks. Answering true lets the caller deliver webhooks.
		 *
		 * @internal
		 *
		 * @since 11.4.0
		 *
		 * @param bool $is_signed Whether the request signature was verified against the blog token.
		 */
		return (bool) apply_filters( 'wcpay_webhook_is_signed_with_blog_token', Rest_Authentication::is_signed_with_blog_token() );
	}

	/**
	 * Retrieve transactions to respond with via API.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 *
	 * @return WP_REST_Response
	 */
	public function handle_webhook( $request ) {
		$body = $request->get_json_params();

		try {
			$this->webhook_processing_service->process( $body );
		} catch ( Invalid_Webhook_Data_Exception $e ) {
			Logger::error( $e );
			return new WP_REST_Response( [ 'result' => self::RESULT_BAD_REQUEST ], 400 );
		} catch ( Exception $e ) {
			Logger::error( $e );
			return new WP_REST_Response( [ 'result' => self::RESULT_ERROR ], 500 );
		}

		return new WP_REST_Response( [ 'result' => self::RESULT_SUCCESS ] );
	}
}
