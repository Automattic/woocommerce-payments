<?php
/**
 * Class WC_Payment_Gateway_WCPay
 *
 * @package WooCommerce\Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Automattic\WooCommerce\StoreApi\Payments\PaymentContext;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Fraud_Meta_Box_Type;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Payment_Capture_Type;
use WCPay\Constants\Payment_Initiated_By;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Type;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Refund_Status;
use WCPay\Exceptions\{Add_Payment_Method_Exception,
	Amount_Too_Large_Exception,
	Amount_Too_Small_Exception,
	API_Merchant_Exception,
	Blocked_By_Fraud_Rules_Exception,
	Process_Payment_Exception,
	Intent_Authentication_Exception,
	API_Exception,
	Invalid_Address_Exception,
	Fraud_Prevention_Enabled_Exception,
	Rate_Limiter_Enabled_Exception,
	Order_ID_Mismatch_Exception,
	Order_Not_Found_Exception};
use WCPay\Core\Server\Request\Cancel_Intention;
use WCPay\Core\Server\Request\Capture_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Create_Setup_Intention;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Core\Server\Request\Get_Setup_Intention;
use WCPay\Core\Server\Request\List_Charge_Refunds;
use WCPay\Core\Server\Request\Refund_Charge;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;
use WCPay\Fraud_Prevention\Fraud_Risk_Tools;
use WCPay\Fraud_Prevention\Models\Rule as Fraud_Rule;
use WCPay\Logger;
use WCPay\Payment_Information;
use WCPay\WooPay\WooPay_Order_Status_Sync;
use WCPay\WooPay\WooPay_Session;
use WCPay\WooPay\WooPay_Utilities;
use WCPay\Session_Rate_Limiter;
use WCPay\Tracker;
use WCPay\Internal\Service\Level3Service;
use WCPay\Internal\Service\OrderService;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\PaymentMethods\Configs\Definitions\LinkDefinition;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;
use WCPay\PaymentMethods\Configs\Utils\PaymentMethodUtils;

/**
 * Gateway class for WooPayments
 */
class WC_Payment_Gateway_WCPay extends WC_Payment_Gateway_CC {

	use WC_Payment_Gateway_WCPay_Subscriptions_Trait;

	/**
	 * Internal ID of the payment gateway.
	 *
	 * @type string
	 */
	const GATEWAY_ID = 'woocommerce_payments';

	const METHOD_ENABLED_KEY = 'enabled';

	/**
	 * Mapping between the client and server accepted params:
	 * - Keys are WCPay client accepted params (in WC_REST_Payments_Settings_Controller).
	 * - Values are WCPay Server accepted params.
	 *
	 * @type array
	 */
	const ACCOUNT_SETTINGS_MAPPING = [
		'account_statement_descriptor'       => 'statement_descriptor',
		'account_statement_descriptor_kanji' => 'statement_descriptor_kanji',
		'account_statement_descriptor_kana'  => 'statement_descriptor_kana',
		'account_business_name'              => 'business_name',
		'account_business_url'               => 'business_url',
		'account_business_support_address'   => 'business_support_address',
		'account_business_support_email'     => 'business_support_email',
		'account_business_support_phone'     => 'business_support_phone',
		'account_branding_logo'              => 'branding_logo',
		'account_branding_icon'              => 'branding_icon',
		'account_branding_primary_color'     => 'branding_primary_color',
		'account_branding_secondary_color'   => 'branding_secondary_color',
		'account_communications_email'       => 'communications_email',

		'deposit_schedule_interval'          => 'deposit_schedule_interval',
		'deposit_schedule_weekly_anchor'     => 'deposit_schedule_weekly_anchor',
		'deposit_schedule_monthly_anchor'    => 'deposit_schedule_monthly_anchor',
	];

	const UPDATE_SAVED_PAYMENT_METHOD = 'wcpay_update_saved_payment_method';
	const UPDATE_CUSTOMER_FROM_ORDER  = 'wcpay_update_customer_from_order';

	/**
	 * The main gateway's form fields in English, without calling the translation functions.
	 *
	 * Used by get_main_gateway_form_fields() before `init`, when translations are not available
	 * yet. Keep this an exact English copy of get_main_gateway_translated_form_fields(); the two
	 * are compared by WC_Payment_Gateway_WCPay_Test::test_untranslated_form_fields_match_translated_definitions.
	 *
	 * @var array
	 */
	private const MAIN_GATEWAY_UNTRANSLATED_FORM_FIELDS = [
		'account_statement_descriptor'      => [
			'type'        => 'account_statement_descriptor',
			'title'       => 'Customer bank statement',
			'description' => 'Edit the way your store name appears on your customers’ bank statements (read more about requirements <a href="https://woocommerce.com/document/woopayments/customization-and-translation/bank-statement-descriptor/" target="_blank" rel="noopener noreferrer">here</a>).',
		],
		'manual_capture'                    => [
			'title'       => 'Manual capture',
			'label'       => 'Issue an authorization on checkout, and capture later.',
			'type'        => 'checkbox',
			'description' => 'Capture card payments within 7 days of authorization. Klarna authorizations expire at 00:00 UTC on the 28th day after the payment request.',
			'default'     => 'no',
		],
		'saved_cards'                       => [
			'title'       => 'Saved cards',
			'label'       => 'Enable payment via saved cards',
			'type'        => 'checkbox',
			'description' => 'If enabled, users will be able to pay with a saved card during checkout. Card details are saved on our platform, not on your store.',
			'default'     => 'yes',
			'desc_tip'    => true,
		],
		'test_mode'                         => [
			'title'       => 'Test mode',
			'label'       => 'Enable test mode',
			'type'        => 'checkbox',
			'description' => 'Simulate transactions using test card numbers.',
			'default'     => 'no',
			'desc_tip'    => true,
		],
		'enable_logging'                    => [
			'title'       => 'Debug log',
			'label'       => 'When enabled debug notes will be added to the log.',
			'type'        => 'checkbox',
			'description' => '',
			'default'     => 'no',
		],
		'fraud_prevention_proxy_support'    => [
			'title'       => 'Shopper IP source',
			'label'       => 'Trust forwarded proxy headers when deriving the shopper IP and country for fraud filters.',
			'type'        => 'checkbox',
			'description' => '',
			'default'     => 'yes',
		],
		'payment_request_details'           => [
			'title'       => 'Payment request buttons',
			'type'        => 'title',
			'description' => '',
		],
		'payment_request_button_type'       => [
			'title'       => 'Button type',
			'type'        => 'select',
			'description' => 'Select the button type you would like to show.',
			'default'     => 'default',
			'desc_tip'    => true,
			'options'     => [
				'default' => 'Only icon',
				'buy'     => 'Buy',
				'donate'  => 'Donate',
				'book'    => 'Book',
			],
		],
		'payment_request_button_theme'      => [
			'title'       => 'Button theme',
			'type'        => 'select',
			'description' => 'Select the button theme you would like to show.',
			'default'     => 'dark',
			'desc_tip'    => true,
			'options'     => [
				'dark'          => 'Dark',
				'light'         => 'Light',
				'light-outline' => 'Light-Outline',
			],
		],
		'payment_request_button_height'     => [
			'title'       => 'Button height',
			'type'        => 'text',
			'description' => 'Enter the height you would like the button to be in pixels. Width will always be 100%.',
			'default'     => '44',
			'desc_tip'    => true,
		],
		'payment_request_button_label'      => [
			'title'       => 'Custom button label',
			'type'        => 'text',
			'description' => 'Enter the custom text you would like the button to have.',
			'default'     => 'Buy now',
			'desc_tip'    => true,
		],
		'payment_request_button_locations'  => [
			'title'             => 'Button locations',
			'type'              => 'multiselect',
			'description'       => 'Select where you would like to display the button.',
			'default'           => [
				'product',
				'cart',
				'checkout',
			],
			'class'             => 'wc-enhanced-select',
			'desc_tip'          => true,
			'options'           => [
				'product'  => 'Product',
				'cart'     => 'Cart',
				'checkout' => 'Checkout',
			],
			'custom_attributes' => [
				'data-placeholder' => 'Select pages',
			],
		],
		'upe_enabled_payment_method_ids'    => [
			'title'   => 'Payments accepted on checkout',
			'type'    => 'multiselect',
			'default' => [ 'card' ],
			'options' => [],
		],
		'payment_request_button_size'       => [
			'title'       => 'Size of the button displayed for Express Checkouts',
			'type'        => 'select',
			'description' => 'Select the size of the button.',
			'default'     => 'medium',
			'desc_tip'    => true,
			'options'     => [
				'small'  => 'Small',
				'medium' => 'Medium',
				'large'  => 'Large',
			],
		],
		'platform_checkout_custom_message'  => [ 'default' => 'By placing this order, you agree to our [terms] and understand our [privacy_policy].' ],
		'express_checkout_product_methods'  => [
			'title'   => 'Express checkout methods on product page',
			'type'    => 'multiselect',
			'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
			'options' => [
				'payment_request' => 'Apple Pay / Google Pay',
				'woopay'          => 'WooPay',
				'amazon_pay'      => 'Amazon Pay',
				'link'            => 'Link',
			],
		],
		'express_checkout_cart_methods'     => [
			'title'   => 'Express checkout methods on cart page',
			'type'    => 'multiselect',
			'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
			'options' => [
				'payment_request' => 'Apple Pay / Google Pay',
				'woopay'          => 'WooPay',
				'amazon_pay'      => 'Amazon Pay',
				'link'            => 'Link',
			],
		],
		'express_checkout_checkout_methods' => [
			'title'   => 'Express checkout methods on checkout page',
			'type'    => 'multiselect',
			'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
			'options' => [
				'payment_request' => 'Apple Pay / Google Pay',
				'woopay'          => 'WooPay',
				'amazon_pay'      => 'Amazon Pay',
				'link'            => 'Link',
			],
		],
	];

	/**
	 * Set a large limit argument for retrieving user tokens.
	 *
	 * @type int
	 */
	const USER_FORMATTED_TOKENS_LIMIT = 100;

	const PROCESS_REDIRECT_ORDER_MISMATCH_ERROR_CODE = 'upe_process_redirect_order_id_mismatched';

	const PROCESS_REDIRECT_RETRYABLE_DECLINE_ERROR_CODE = 'upe_process_redirect_retryable_decline';

	const PROCESS_REDIRECT_CANCELLED_INTENT_ERROR_CODE = 'upe_process_redirect_cancelled_intent';

	/**
	 * Payment provider error code and decline code combinations after which the customer
	 * can retry the payment with a different payment method, so the order is left in
	 * pending status.
	 *
	 * @type array<string, string[]>
	 */
	const RETRYABLE_DECLINE_CODES = [
		'payment_intent_authentication_failure' => [
			'klarna_payment_declined',
		],
		'payment_intent_payment_attempt_failed' => [
			'klarna_payment_declined',
		],
		'payment_method_provider_decline'       => [
			'partner_high_risk_customer',
			'partner_generic_decline',
		],
	];

	/**
	 * Client for making requests to the WooCommerce Payments API
	 *
	 * @var WC_Payments_API_Client
	 */
	protected $payments_api_client;

	/**
	 * WC_Payments_Account instance to get information about the account
	 *
	 * @var WC_Payments_Account
	 */
	protected $account;

	/**
	 * WC_Payments_Customer instance for working with customer information
	 *
	 * @var WC_Payments_Customer_Service
	 */
	protected $customer_service;

	/**
	 * WC_Payments_Token instance for working with customer tokens
	 *
	 * @var WC_Payments_Token_Service
	 */
	protected $token_service;

	/**
	 * WC_Payments_Order_Service instance
	 *
	 * @var WC_Payments_Order_Service
	 */
	protected $order_service;

	/**
	 * WC_Payments_Action_Scheduler_Service instance for scheduling ActionScheduler jobs.
	 *
	 * @var WC_Payments_Action_Scheduler_Service
	 */
	private $action_scheduler_service;

	/**
	 * Session_Rate_Limiter instance for limiting failed transactions.
	 *
	 * @var Session_Rate_Limiter|null
	 */
	protected $failed_transaction_rate_limiter;

	/**
	 * Mapping between capability keys and payment type keys
	 *
	 * @var array
	 */
	protected $payment_method_capability_key_map;

	/**
	 * WooPay utilities.
	 *
	 * @var WooPay_Utilities
	 */
	protected $woopay_util;

	/**
	 * Duplicate payment prevention service.
	 *
	 * @var Duplicate_Payment_Prevention_Service
	 */
	protected $duplicate_payment_prevention_service;

	/**
	 * Duplicate payment methods detection service
	 *
	 * @var Duplicates_Detection_Service
	 */
	protected $duplicate_payment_methods_detection_service;

	/**
	 * WC_Payments_Localization_Service instance.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	protected $localization_service;

	/**
	 * WC_Payments_Fraud_Service instance to get information about fraud services.
	 *
	 * @var WC_Payments_Fraud_Service
	 */
	protected $fraud_service;

	/**
	 * UPE Payment Method for gateway.
	 *
	 * @var UPE_Payment_Method
	 */
	protected $payment_method;

	/**
	 * Array mapping payment method string IDs to classes
	 *
	 * @var UPE_Payment_Method[]
	 */
	protected $payment_methods = [];

	/**
	 * Stripe payment method type ID.
	 *
	 * @var string
	 */
	protected $stripe_id;

	/**
	 * The charge of the intent being handled, set right before attach_exchange_info_to_order() so that it can read
	 * the exchange rate from its balance transaction instead of fetching the same charge again. That call clears it.
	 *
	 * @var WC_Payments_API_Charge|null
	 */
	private $intent_charge = null;

	/**
	 * WC_Payment_Gateway_WCPay constructor.
	 *
	 * @param WC_Payments_API_Client               $payments_api_client                  - WooCommerce Payments API client.
	 * @param WC_Payments_Account                  $account                              - Account class instance.
	 * @param WC_Payments_Customer_Service         $customer_service                     - Customer class instance.
	 * @param WC_Payments_Token_Service            $token_service                        - Token class instance.
	 * @param WC_Payments_Action_Scheduler_Service $action_scheduler_service             - Action Scheduler service instance.
	 * @param UPE_Payment_Method                   $payment_method                       - Specific UPE_Payment_Method instance for gateway.
	 * @param array                                $payment_methods                      - Array of UPE payment methods.
	 * @param WC_Payments_Order_Service            $order_service                        - Order class instance.
	 * @param Duplicate_Payment_Prevention_Service $duplicate_payment_prevention_service - Service for preventing duplicate payments.
	 * @param WC_Payments_Localization_Service     $localization_service                 - Localization service instance.
	 * @param WC_Payments_Fraud_Service            $fraud_service                        - Fraud service instance.
	 * @param Duplicates_Detection_Service         $duplicate_payment_methods_detection_service - Service for finding duplicate enabled payment methods.
	 * @param Session_Rate_Limiter|null            $failed_transaction_rate_limiter      - Rate Limiter for failed transactions.
	 */
	public function __construct(
		WC_Payments_API_Client $payments_api_client,
		WC_Payments_Account $account,
		WC_Payments_Customer_Service $customer_service,
		WC_Payments_Token_Service $token_service,
		WC_Payments_Action_Scheduler_Service $action_scheduler_service,
		UPE_Payment_Method $payment_method,
		array $payment_methods,
		WC_Payments_Order_Service $order_service,
		Duplicate_Payment_Prevention_Service $duplicate_payment_prevention_service,
		WC_Payments_Localization_Service $localization_service,
		WC_Payments_Fraud_Service $fraud_service,
		Duplicates_Detection_Service $duplicate_payment_methods_detection_service,
		?Session_Rate_Limiter $failed_transaction_rate_limiter = null
	) {
		$this->payment_methods = $payment_methods;
		$this->payment_method  = $payment_method;
		$this->stripe_id       = $payment_method->get_id();

		$this->payments_api_client                         = $payments_api_client;
		$this->account                                     = $account;
		$this->customer_service                            = $customer_service;
		$this->token_service                               = $token_service;
		$this->action_scheduler_service                    = $action_scheduler_service;
		$this->failed_transaction_rate_limiter             = $failed_transaction_rate_limiter;
		$this->order_service                               = $order_service;
		$this->duplicate_payment_prevention_service        = $duplicate_payment_prevention_service;
		$this->localization_service                        = $localization_service;
		$this->fraud_service                               = $fraud_service;
		$this->duplicate_payment_methods_detection_service = $duplicate_payment_methods_detection_service;

		$this->id           = static::GATEWAY_ID;
		$this->icon         = $this->get_theme_icon();
		$this->has_fields   = true;
		$this->method_title = 'WooPayments';

		$this->description = '';
		$this->supports    = [
			'products',
			'refunds',
		];

		if ( 'card' !== $this->stripe_id ) {
			$this->id = self::GATEWAY_ID . '_' . $this->stripe_id;
		}

		/**
		 * FLAG: PAYMENT_METHODS_LIST
		 * Once all payment methods are converted to use definitions, they will all
		 * have a get_stripe_id() method that can be used instead of this map.
		 */

		// Capabilities have different keys than the payment method ID's,
		// so instead of appending '_payments' to the end of the ID, it'll be better
		// to have a map for it instead, just in case the pattern changes.
		$this->payment_method_capability_key_map = [
			'alipay'            => 'alipay_payments',
			'amazon_pay'        => 'amazon_pay_payments',
			'apple_pay'         => 'card_payments',
			'sofort'            => 'sofort_payments',
			'giropay'           => 'giropay_payments',
			'google_pay'        => 'card_payments',
			'bancontact'        => 'bancontact_payments',
			'eps'               => 'eps_payments',
			'ideal'             => 'ideal_payments',
			'p24'               => 'p24_payments',
			'card'              => 'card_payments',
			'sepa_debit'        => 'sepa_debit_payments',
			'au_becs_debit'     => 'au_becs_debit_payments',
			'link'              => 'link_payments',
			'affirm'            => 'affirm_payments',
			'afterpay_clearpay' => 'afterpay_clearpay_payments',
			'klarna'            => 'klarna_payments',
			'grabpay'           => 'grabpay_payments',
			'jcb'               => 'jcb_payments',
			'multibanco'        => 'multibanco_payments',
			'wechat_pay'        => 'wechat_pay_payments',
		];

		// WooPay utilities.
		$this->woopay_util = new WooPay_Utilities();

		// Load the settings.
		$this->init_settings();

		// Check if subscriptions are enabled and add support for them.
		$this->maybe_init_subscriptions();

		// If the setting to enable saved cards is enabled, then we should support tokenization and adding payment methods.
		if ( $this->is_saved_cards_enabled() ) {
			array_push( $this->supports, 'tokenization', 'add_payment_method' );
		}

		// enabling the custom place order button for express checkout methods (Apple Pay, Google Pay, Amazon Pay)
		// only when the feature is available. Other payment methods like WooPay or card will return `false` for `is_express_checkout()`.
		if ( property_exists( $this, 'has_custom_place_order_button' ) && $this->payment_method->is_express_checkout() && \WC_Payments::get_gateway()->is_express_checkout_in_payment_methods_enabled() ) {
			$this->has_custom_place_order_button = true;
			$this->has_fields                    = false;
		}
	}

	/**
	 * Return the gateway's title.
	 *
	 * @return string
	 */
	public function get_title() {
		if ( ! $this->title ) {
			$this->title        = $this->payment_method->get_title( $this->get_account_country() );
			$this->method_title = "WooPayments ($this->title)";
		}
		return parent::get_title();
	}

	/**
	 * Return the gateway's method title.
	 * Constructs the title in the format "WooPayments (Payment Method Name)".
	 *
	 * @return string
	 */
	public function get_method_title() {
		$payment_method_title = $this->payment_method->get_title( $this->get_account_country() );
		return "WooPayments ($payment_method_title)";
	}

	/**
	 * Get the form fields after they are initialized.
	 *
	 * @return array of options
	 */
	public function get_form_fields() {
		$this->form_fields = [
			'enabled' => [
				'type'    => 'checkbox',
				'default' => 'no',
			],
		];

		if ( self::GATEWAY_ID === $this->id ) {
			$this->form_fields = array_merge( $this->form_fields, $this->get_main_gateway_form_fields() );
		}

		return parent::get_form_fields();
	}

	/**
	 * Returns the form fields which only the main gateway registers.
	 *
	 * Called during the gateway's constructor on `plugins_loaded`, which is before translations
	 * are available: WC_Settings_API::init_settings() reads the field defaults when the settings
	 * row does not exist yet (a fresh install), and get_option() does the same for any single
	 * setting missing from an existing row. Building the labels that early triggers the
	 * `_load_textdomain_just_in_time` notice, so until `init` has run the fields are returned
	 * in English. Nothing reads their text before then: the settings screen is rendered by the
	 * React app, and the REST controllers which expose these fields run on `rest_api_init`.
	 *
	 * @return array
	 */
	private function get_main_gateway_form_fields() {
		if ( ! did_action( 'init' ) ) {
			return self::MAIN_GATEWAY_UNTRANSLATED_FORM_FIELDS;
		}

		return $this->get_main_gateway_translated_form_fields();
	}

	/**
	 * Returns the main gateway's form fields with their translated text.
	 *
	 * Only called once `init` has run, so the translations are available. Any change here must
	 * be copied, in English, to MAIN_GATEWAY_UNTRANSLATED_FORM_FIELDS.
	 *
	 * @return array
	 */
	private function get_main_gateway_translated_form_fields() {
		$fields = [
			'account_statement_descriptor'      => [
				'type'        => 'account_statement_descriptor',
				'title'       => __( 'Customer bank statement', 'woocommerce-payments' ),
				'description' => WC_Payments_Utils::esc_interpolated_html(
					__( 'Edit the way your store name appears on your customers’ bank statements (read more about requirements <a>here</a>).', 'woocommerce-payments' ),
					[ 'a' => '<a href="https://woocommerce.com/document/woopayments/customization-and-translation/bank-statement-descriptor/" target="_blank" rel="noopener noreferrer">' ]
				),
			],
			'manual_capture'                    => [
				'title'       => __( 'Manual capture', 'woocommerce-payments' ),
				'label'       => __( 'Issue an authorization on checkout, and capture later.', 'woocommerce-payments' ),
				'type'        => 'checkbox',
				'description' => __( 'Capture card payments within 7 days of authorization. Klarna authorizations expire at 00:00 UTC on the 28th day after the payment request.', 'woocommerce-payments' ),
				'default'     => 'no',
			],
			'saved_cards'                       => [
				'title'       => __( 'Saved cards', 'woocommerce-payments' ),
				'label'       => __( 'Enable payment via saved cards', 'woocommerce-payments' ),
				'type'        => 'checkbox',
				'description' => __( 'If enabled, users will be able to pay with a saved card during checkout. Card details are saved on our platform, not on your store.', 'woocommerce-payments' ),
				'default'     => 'yes',
				'desc_tip'    => true,
			],
			'test_mode'                         => [
				'title'       => __( 'Test mode', 'woocommerce-payments' ),
				'label'       => __( 'Enable test mode', 'woocommerce-payments' ),
				'type'        => 'checkbox',
				'description' => __( 'Simulate transactions using test card numbers.', 'woocommerce-payments' ),
				'default'     => 'no',
				'desc_tip'    => true,
			],
			'enable_logging'                    => [
				'title'       => __( 'Debug log', 'woocommerce-payments' ),
				'label'       => __( 'When enabled debug notes will be added to the log.', 'woocommerce-payments' ),
				'type'        => 'checkbox',
				'description' => '',
				'default'     => 'no',
			],
			'fraud_prevention_proxy_support'    => [
				'title'       => __( 'Shopper IP source', 'woocommerce-payments' ),
				'label'       => __( 'Trust forwarded proxy headers when deriving the shopper IP and country for fraud filters.', 'woocommerce-payments' ),
				'type'        => 'checkbox',
				'description' => '',
				'default'     => 'yes',
			],
			'payment_request_details'           => [
				'title'       => __( 'Payment request buttons', 'woocommerce-payments' ),
				'type'        => 'title',
				'description' => '',
			],
			'payment_request_button_type'       => [
				'title'       => __( 'Button type', 'woocommerce-payments' ),
				'type'        => 'select',
				'description' => __( 'Select the button type you would like to show.', 'woocommerce-payments' ),
				'default'     => 'default',
				'desc_tip'    => true,
				'options'     => [
					'default' => __( 'Only icon', 'woocommerce-payments' ),
					'buy'     => __( 'Buy', 'woocommerce-payments' ),
					'donate'  => __( 'Donate', 'woocommerce-payments' ),
					'book'    => __( 'Book', 'woocommerce-payments' ),
				],
			],
			'payment_request_button_theme'      => [
				'title'       => __( 'Button theme', 'woocommerce-payments' ),
				'type'        => 'select',
				'description' => __( 'Select the button theme you would like to show.', 'woocommerce-payments' ),
				'default'     => 'dark',
				'desc_tip'    => true,
				'options'     => [
					'dark'          => __( 'Dark', 'woocommerce-payments' ),
					'light'         => __( 'Light', 'woocommerce-payments' ),
					'light-outline' => __( 'Light-Outline', 'woocommerce-payments' ),
				],
			],
			'payment_request_button_height'     => [
				'title'       => __( 'Button height', 'woocommerce-payments' ),
				'type'        => 'text',
				'description' => __( 'Enter the height you would like the button to be in pixels. Width will always be 100%.', 'woocommerce-payments' ),
				'default'     => '44',
				'desc_tip'    => true,
			],
			'payment_request_button_label'      => [
				'title'       => __( 'Custom button label', 'woocommerce-payments' ),
				'type'        => 'text',
				'description' => __( 'Enter the custom text you would like the button to have.', 'woocommerce-payments' ),
				'default'     => __( 'Buy now', 'woocommerce-payments' ),
				'desc_tip'    => true,
			],
			'payment_request_button_locations'  => [
				'title'             => __( 'Button locations', 'woocommerce-payments' ),
				'type'              => 'multiselect',
				'description'       => __( 'Select where you would like to display the button.', 'woocommerce-payments' ),
				'default'           => [
					'product',
					'cart',
					'checkout',
				],
				'class'             => 'wc-enhanced-select',
				'desc_tip'          => true,
				'options'           => [
					'product'  => __( 'Product', 'woocommerce-payments' ),
					'cart'     => __( 'Cart', 'woocommerce-payments' ),
					'checkout' => __( 'Checkout', 'woocommerce-payments' ),
				],
				'custom_attributes' => [
					'data-placeholder' => __( 'Select pages', 'woocommerce-payments' ),
				],
			],
			'upe_enabled_payment_method_ids'    => [
				'title'   => __( 'Payments accepted on checkout', 'woocommerce-payments' ),
				'type'    => 'multiselect',
				'default' => [ 'card' ],
				'options' => [],
			],
			'payment_request_button_size'       => [
				'title'       => __( 'Size of the button displayed for Express Checkouts', 'woocommerce-payments' ),
				'type'        => 'select',
				'description' => __( 'Select the size of the button.', 'woocommerce-payments' ),
				'default'     => 'medium',
				'desc_tip'    => true,
				'options'     => [
					'small'  => __( 'Small', 'woocommerce-payments' ),
					'medium' => __( 'Medium', 'woocommerce-payments' ),
					'large'  => __( 'Large', 'woocommerce-payments' ),
				],
			],
			'platform_checkout_custom_message'  => [ 'default' => __( 'By placing this order, you agree to our [terms] and understand our [privacy_policy].', 'woocommerce-payments' ) ],
			'express_checkout_product_methods'  => [
				'title'   => __( 'Express checkout methods on product page', 'woocommerce-payments' ),
				'type'    => 'multiselect',
				'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
				'options' => [
					'payment_request' => __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
					'woopay'          => __( 'WooPay', 'woocommerce-payments' ),
					'amazon_pay'      => __( 'Amazon Pay', 'woocommerce-payments' ),
					'link'            => __( 'Link', 'woocommerce-payments' ),
				],
			],
			'express_checkout_cart_methods'     => [
				'title'   => __( 'Express checkout methods on cart page', 'woocommerce-payments' ),
				'type'    => 'multiselect',
				'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
				'options' => [
					'payment_request' => __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
					'woopay'          => __( 'WooPay', 'woocommerce-payments' ),
					'amazon_pay'      => __( 'Amazon Pay', 'woocommerce-payments' ),
					'link'            => __( 'Link', 'woocommerce-payments' ),
				],
			],
			'express_checkout_checkout_methods' => [
				'title'   => __( 'Express checkout methods on checkout page', 'woocommerce-payments' ),
				'type'    => 'multiselect',
				'default' => [ 'payment_request', 'woopay', 'amazon_pay' ],
				'options' => [
					'payment_request' => __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
					'woopay'          => __( 'WooPay', 'woocommerce-payments' ),
					'amazon_pay'      => __( 'Amazon Pay', 'woocommerce-payments' ),
					'link'            => __( 'Link', 'woocommerce-payments' ),
				],
			],
		];

		return $fields;
	}

	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'init', [ $this, 'maybe_update_properties_with_country' ] );

		// Only add certain actions/filter if this is the main gateway (i.e. not split UPE).
		if ( self::GATEWAY_ID === $this->id ) {
			add_filter( 'woocommerce_order_actions', [ $this, 'add_order_actions' ] );
			add_action( 'woocommerce_order_action_capture_charge', [ $this, 'capture_charge' ] );
			add_action( 'woocommerce_order_action_cancel_authorization', [ $this, 'cancel_authorization' ] );
			add_action( 'woocommerce_order_status_cancelled', [ $this->order_service, 'cancel_authorizations_on_order_status_change' ] );
			add_action( 'woocommerce_order_status_completed', [ $this->order_service, 'capture_authorization_on_order_status_change' ], 10, 1 );

			add_action( 'wp_ajax_update_order_status', [ $this, 'update_order_status' ] );
			add_action( 'wp_ajax_nopriv_update_order_status', [ $this, 'update_order_status' ] );

			add_action( 'wp_ajax_create_setup_intent', [ $this, 'create_setup_intent_ajax' ] );

			// Update the current request logged_in cookie after a guest user is created to avoid nonce inconsistencies.
			add_action( 'set_logged_in_cookie', [ $this, 'set_cookie_on_current_request' ] );

			add_action( self::UPDATE_SAVED_PAYMENT_METHOD, [ $this, 'update_saved_payment_method' ], 10, 3 );
			add_action( self::UPDATE_CUSTOMER_FROM_ORDER, [ $this, 'update_customer_from_order' ], 10, 4 );

			add_action( 'woocommerce_update_order', [ $this, 'schedule_order_tracking' ], 10, 2 );
			add_action( 'woocommerce_rest_checkout_process_payment_with_context', [ $this, 'setup_payment_error_handler' ], 10, 2 );

			add_filter( 'rest_request_before_callbacks', [ $this, 'remove_all_actions_on_preflight_check' ], 10, 3 );

			add_action( 'woocommerce_settings_save_general', [ $this, 'update_fraud_rules_based_on_general_options' ], 20 );

			// On a fresh install the defaults were first read on `plugins_loaded`, before translations
			// were available. Read them again as `init` starts, ahead of install_actions(), so we can
			// persist and localize the entire settings array properly.
			add_action( 'init', [ $this, 'init_settings' ], 0 );
		}

		$this->maybe_init_subscriptions_hooks();
	}

	/**
	 * Updates icon and title using the account country.
	 * This method runs on init is not in the controller because get_account_country might
	 * make a request to the API if the account data is not cached.
	 * Needed for classic checkout.
	 *
	 * @return void
	 */
	public function maybe_update_properties_with_country(): void {
		if ( \WCPay\PaymentMethods\Configs\Definitions\AfterpayDefinition::get_id() !== $this->stripe_id ) {
			return;
		}

		$account_country = $this->get_account_country();
		$this->icon      = $this->payment_method->get_icon( $account_country );
		$this->title     = $this->payment_method->get_title( $account_country );
	}

	/**
	 * Displays HTML tags for WC payment gateway radio button content.
	 */
	public function display_gateway_html() {
		?>
			<div class="wcpay-upe-element" data-payment-method-type="<?php echo esc_attr( $this->stripe_id ); ?>"></div>
		<?php
	}

	/**
	 * Renders the credit card input fields needed to get the user's payment information on the checkout page.
	 *
	 * We also add the JavaScript which drives the UI.
	 */
	public function payment_fields() {
		/**
		 * Fires to set the gateway for the UPE payment fields.
		 *
		 * @since 5.5.0
		 *
		 * @param string $payment_type_id The selected Stripe payment type ID.
		 */
		do_action( 'wc_payments_set_gateway', $this->get_selected_stripe_payment_type_id() );
		/**
		 * Fires to render the UPE payment fields on the checkout page.
		 *
		 * @since 5.0.0
		 */
		do_action( 'wc_payments_add_upe_payment_fields' );
	}

	/**
	 * Adds a token to current user from a setup intent id.
	 *
	 * @param string  $setup_intent_id ID of the setup intent.
	 * @param WP_User $user            User to add token to.
	 *
	 * @return WC_Payment_Token_CC|WC_Payment_Token_WCPay_SEPA|null The added token.
	 */
	public function create_token_from_setup_intent( $setup_intent_id, $user ) {
		try {
			$setup_intent_request = Get_Setup_Intention::create( $setup_intent_id );
			/** @var WC_Payments_API_Setup_Intention $setup_intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
			$setup_intent = $setup_intent_request->send();

			$payment_method_id = $setup_intent->get_payment_method_id();
			// TODO: When adding SEPA and Sofort, we will need a new API call to get the payment method and from there get the type.
			// Leaving 'card' as a hardcoded value for now to avoid the extra API call.
			// $payment_method = $this->payment_methods['card'];// Maybe this should be enforced.
			$payment_method = $this->payment_method;

			return $payment_method->get_payment_token_for_user( $user, $payment_method_id );
		} catch ( Exception $e ) {
			wc_add_notice( WC_Payments_Utils::get_filtered_error_message( $e ), 'error', [ 'icon' => 'error' ] );
			Logger::log( 'Error when adding payment method: ' . $e->getMessage() );
		}

		return null;
	}

	/**
	 * Validate order_id received from the request vs value saved in the intent metadata.
	 * Throw an exception if they're not matched.
	 *
	 * @param  WC_Order $order The received order to process.
	 * @param  array    $intent_metadata The metadata of attached intent to the order.
	 *
	 * @return void
	 * @throws Process_Payment_Exception
	 */
	private function validate_order_id_received_vs_intent_meta_order_id( WC_Order $order, array $intent_metadata ): void {
		$intent_meta_order_id_raw = $intent_metadata['order_id'] ?? '';
		$intent_meta_order_id     = is_numeric( $intent_meta_order_id_raw ) ? intval( $intent_meta_order_id_raw ) : 0;

		if ( $order->get_id() !== $intent_meta_order_id ) {
			Logger::error(
				sprintf(
					'UPE Process Redirect Payment - Order ID mismatched. Received: %1$d. Intent Metadata Value: %2$d',
					$order->get_id(),
					$intent_meta_order_id
				)
			);

			throw new Process_Payment_Exception(
				__( "We're not able to process this payment due to the order ID mismatch. Please try again later.", 'woocommerce-payments' ),
				self::PROCESS_REDIRECT_ORDER_MISMATCH_ERROR_CODE
			);
		}
	}

	/**
	 * If we're in a WooPay preflight check, remove all the checkout order processed
	 * actions to prevent a quantity reduction of the available resources.
	 *
	 * @param mixed           $response The response object.
	 * @param mixed           $handler The handler used for the response.
	 * @param WP_REST_Request $request The request used to generate the response.
	 *
	 * @return mixed
	 */
	public function remove_all_actions_on_preflight_check( $response, $handler, $request ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$payment_data = $this->get_request_payment_data( $request );
		if ( ! empty( $payment_data['is-woopay-preflight-check'] ) ) {
			// Only WooPay can request a dry run that skips checkout side effects.
			if ( ! $this->is_request_composed_by_woopay() ) {
				// A malformed or stale vouch logs its own reason; a missing one and an ignored
				// signature do not, and those are what a legitimate WooPay preflight would hit.
				Logger::log(
					sprintf(
						'WooPay preflight rejected: %s, and %s.',
						isset( $_SERVER[ WooPay_Session::VOUCH_HEADER ] ) ? 'the vouch did not verify' : 'no vouch was sent',
						WC_Payments_Features::is_woopay_force_signed_requests_enabled() ? 'the request is not signed with the blog token' : 'this store does not accept a blog token signature'
					)
				);

				return new WP_Error(
					'wcpay_invalid_woopay_preflight',
					__( "We're not able to verify this WooPay preflight request. Please try again.", 'woocommerce-payments' ),
					[ 'status' => 403 ]
				);
			}

			remove_all_actions( 'woocommerce_store_api_checkout_update_order_meta' );
			remove_all_actions( 'woocommerce_store_api_checkout_order_processed' );
			// Avoid increasing coupon usage count during preflight check.
			remove_all_actions( 'woocommerce_order_status_pending' );

			// Avoid creating new accounts during preflight check.
			remove_all_filters( 'woocommerce_checkout_registration_required' );

			// Keep coupon usage limits on, but don't hold a use: the dry run never releases it, so
			// the real checkout would count it. Last, so no other filter can put the hold back.
			add_filter( 'woocommerce_coupon_hold_minutes', '__return_zero', PHP_INT_MAX );
		}

		return $response;
	}

	/**
	 * Whether WooPay authenticated the current request with an attestation or signature.
	 *
	 * @return bool True if the request carries valid WooPay proof.
	 */
	private function is_request_composed_by_woopay(): bool {
		return WooPay_Session::is_request_vouched_by_woopay() || WooPay_Session::is_authenticated_by_blog_token_signature();
	}

	/**
	 * Records that the order was completed through WooPay, only when WooPay proved it composed this
	 * attempt. Any other payment attempt clears the meta, so it reflects the attempt that actually
	 * paid the order rather than an earlier or unrelated one.
	 *
	 * @param WC_Order $order                         The order being paid.
	 * @param bool     $is_request_composed_by_woopay Whether the request carries WooPay's proof.
	 */
	private function update_woopay_order_flag( WC_Order $order, bool $is_request_composed_by_woopay ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST['is_woopay'] ) && $is_request_composed_by_woopay ) {
			$order->add_meta_data( 'is_woopay', '1', true );
			$order->save_meta_data();
		} elseif ( $order->meta_exists( 'is_woopay' ) ) {
			$order->delete_meta_data( 'is_woopay' );
			$order->save_meta_data();
		}
	}

	/**
	 * Checks if the request is to the Store API checkout.
	 *
	 * @return bool True if the request is to the Store API checkout, false otherwise.
	 */
	protected function is_request_to_store_api_checkout() {
		if ( ! \WC_Payments_Utils::is_store_api_request() ) {
			return false;
		}

		return false !== strpos( $GLOBALS['wp']->query_vars['rest_route'], '/checkout' );
	}

	/**
	 * Gets and formats payment request data.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return array
	 */
	private function get_request_payment_data( \WP_REST_Request $request ) {
		$payment_data = [];
		if ( ! empty( $request['payment_data'] ) ) {
			foreach ( $request['payment_data'] as $data ) {
				$payment_data[ sanitize_key( $data['key'] ) ] = wc_clean( $data['value'] );
			}
		}

		return $payment_data;
	}

	/**
	 * Proceed with current request using new login session (to ensure consistent nonce).
	 * Only apply during the checkout process with the account creation.
	 *
	 * @param string $cookie New cookie value.
	 */
	public function set_cookie_on_current_request( $cookie ) {
		if ( defined( 'WOOCOMMERCE_CHECKOUT' ) && WOOCOMMERCE_CHECKOUT && did_action( 'woocommerce_created_customer' ) > 0 ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		}
	}

	/**
	 * Check if the payment gateway is connected. This method is also used by
	 * external plugins to check if a connection has been established.
	 */
	public function is_connected() {
		return $this->account->is_stripe_connected();
	}

	/**
	 * Checks if the account has not completed onboarding due to users abandoning the process half way.
	 * Also used by WC Core to complete the task "Set up WooPayments".
	 * Called directly by WooCommerce Core.
	 *
	 * @return bool
	 */
	public function is_account_partially_onboarded(): bool {
		return $this->account->is_stripe_connected() && ! $this->account->is_details_submitted();
	}

	/**
	 * Returns the URL of the configuration screen for this gateway, for use in internal links.
	 * Called directly by WooCommerce Core.
	 *
	 * @return string URL of the configuration screen for this gateway
	 */
	public static function get_settings_url() {
		return WC_Payments_Admin_Settings::get_settings_url();
	}

	/**
	 * Text provided to users during onboarding setup.
	 * Called directly by WooCommerce Core.
	 *
	 * @return string
	 */
	public function get_setup_help_text() {
		return __( 'Next we’ll ask you to share a few details about your business to create your account.', 'woocommerce-payments' );
	}

	/**
	 * Get the connection URL.
	 * Called directly by WooCommerce Core.
	 *
	 * @return string Connection URL.
	 */
	public function get_connection_url() {
		// If we have an account, `Set up` will be shown instead of `Connect`.
		if ( $this->is_connected() ) {
			return '';
		}

		// Note: Payments Task is not a very accurate from value, but it is the best we can do, for now.
		return WC_Payments_Utils::decode_html_entities( WC_Payments_Account::get_connect_url( WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK ) );
	}

	/**
	 * Add a url to the admin order page that links directly to the transactions detail view for authorized intent statuses.
	 *
	 * Called directly by WooCommerce Core.
	 *
	 * @since 1.4.0
	 *
	 * @param WC_Order $order The context passed into this function when the user view the order details page in WordPress admin.
	 * @return string
	 */
	public function get_transaction_url( $order ) {
		$intent_status = $this->order_service->get_intention_status_for_order( $order );
		if ( ! in_array( $intent_status, Intent_Status::AUTHORIZED_STATUSES, true ) ) {
			return '';
		}

		$intent_id = $this->order_service->get_intent_id_for_order( $order );
		$charge_id = $this->order_service->get_charge_id_for_order( $order );

		return WC_Payments_Utils::compose_transaction_url( $intent_id, $charge_id );
	}

	/**
	 * Returns true if the gateway needs additional configuration, false if it's ready to use.
	 *
	 * @see WC_Payment_Gateway::needs_setup
	 * @return bool
	 */
	public function needs_setup() {
		if ( ! $this->is_connected() ) {
			return true;
		}

		$account_status = $this->account->get_account_status_data();
		return parent::needs_setup() || ! empty( $account_status['error'] ) || ! $account_status['paymentsEnabled'];
	}

	/**
	 * Returns whether a store that is not in test mode needs to set https
	 * in the checkout
	 *
	 * @return boolean True if needs to set up forced ssl in checkout or https
	 */
	public function needs_https_setup() {
		return ! WC_Payments::mode()->is_test() && ! wc_checkout_is_https();
	}

	/**
	 * Checks if the gateway is enabled, and also if it's configured enough to accept payments from customers.
	 *
	 * Use parent method value alongside other business rules to make the decision.
	 *
	 * @return bool Whether the gateway is enabled and ready to accept payments.
	 */
	public function is_available() {
		// Express checkout methods (Apple Pay, Google Pay, Amazon Pay) are only available
		// in the payment methods list when the feature is enabled. Otherwise, they appear
		// as separate express checkout buttons.
		if ( $this->payment_method->is_express_checkout() && ! is_admin() ) {
			if ( ! WC_Payments::get_gateway()->is_express_checkout_in_payment_methods_enabled() ) {
				return false;
			}
		}

		return $this->check_base_availability();
	}

	/**
	 * Checks base availability without checkout-page-specific restrictions.
	 * Used by is_available_for_express_checkout() for payment methods that are
	 * only available via express checkout (e.g., Amazon Pay).
	 *
	 * @return bool
	 */
	protected function check_base_availability() {
		if ( ! WC_Payments::get_gateway()->is_enabled() ) {
			return false;
		}

		// WC_Payment_Gateway::is_available(), called last, is false unless the gateway is enabled.
		// Most split gateways are disabled, so answer before the overridable per-method checks, which are then not called.
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		$payment_method_id         = $this->payment_method->get_id();
		$processing_payment_method = $this->payment_methods[ $payment_method_id ];
		if ( ! $processing_payment_method->is_enabled_at_checkout( $this->get_account_country() ) ) {
			return false;
		}

		$payment_method_statuses  = $this->get_upe_enabled_payment_method_statuses();
		$stripe_key               = $this->get_payment_method_capability_key_map()[ $payment_method_id ] ?? null;
		$is_payment_method_active = array_key_exists( $stripe_key, $payment_method_statuses ) && 'active' === $payment_method_statuses[ $stripe_key ]['status'];
		if ( false === $is_payment_method_active ) {
			return false;
		}

		if ( ! $this->payment_method->is_reusable() && is_add_payment_method_page() ) {
			return false;
		}

		// Disable the gateway if using live mode without HTTPS set up or the currency is not
		// available in the country of the account.
		if ( $this->needs_https_setup() || ! $this->is_available_for_current_currency() ) {
			return false;
		}

		if ( in_array( $this->payment_method->get_id(), [ Payment_Method::AFTERPAY, Payment_Method::AFFIRM ], true ) && is_wc_endpoint_url( 'order-pay' ) ) {
			$order = WC_Payments_Utils::get_authorized_order_from_payment_link();

			if ( $order ) {
				$address = $this->retrieve_usable_shipping_data_from_order( $order );
				if ( ! $address ) {
					return false;
				}
				if ( Payment_Method::AFFIRM === $this->payment_method->get_id() && empty( $address['name'] ) ) {
					return false;
				}
			}
		}

		// Disable the gateway if it should not be displayed on the checkout page.
		$is_gateway_enabled = in_array( $this->stripe_id, $this->get_payment_method_ids_enabled_at_checkout(), true );
		if ( ! $is_gateway_enabled ) {
			return false;
		}

		return parent::is_available() && ! $this->needs_setup();
	}

	/**
	 * Checks if the gateway is available for express checkout.
	 * This bypasses checkout-page-specific restrictions for payment methods
	 * that are only available via express checkout buttons.
	 *
	 * @return bool
	 */
	public function is_available_for_express_checkout() {
		if ( is_admin() ) {
			// In admin context (e.g. block editor preview), skip full availability
			// checks. check_base_availability() includes runtime checks (HTTPS,
			// currency, capability status) that can fail without an active cart
			// or customer session. A simple enabled check is sufficient here.
			return WC_Payments::get_gateway()->is_enabled() && $this->is_enabled();
		}

		return $this->check_base_availability();
	}

	/**
	 * Overrides the parent method by adding an additional check to see if the tokens list is empty.
	 * If it is, the method avoids displaying the HTML element with an empty line to maintain a clean user interface and remove unnecessary space.
	 *
	 * @return void
	 */
	public function saved_payment_methods() {
		if ( empty( $this->get_tokens() ) ) {
			return;
		}

		parent::saved_payment_methods();
	}

	/**
	 * Checks if the setting to allow the user to save cards is enabled.
	 *
	 * @return bool Whether the setting to allow saved cards is enabled or not.
	 */
	public function is_saved_cards_enabled() {
		return 'yes' === $this->get_option( 'saved_cards' );
	}

	/**
	 * Checks if the setting to show the payment request buttons is enabled.
	 *
	 * @return bool Whether the setting to show the payment request buttons is enabled or not.
	 */
	public function is_payment_request_enabled() {
		$google_pay_gateway = WC_Payments::get_payment_gateway_by_id( \WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::get_id() );
		if ( $google_pay_gateway && $google_pay_gateway->is_enabled() ) {
			return true;
		}

		// Fallback, just in case.
		$apple_pay_gateway = WC_Payments::get_payment_gateway_by_id( \WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition::get_id() );
		if ( $apple_pay_gateway && $apple_pay_gateway->is_enabled() ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether express checkout methods should appear in the payment methods list
	 * instead of as separate express buttons.
	 *
	 * Requires both the dynamic checkout place order button feature flag
	 * and the express_checkout_in_payment_methods gateway setting.
	 *
	 * @return bool
	 */
	public function is_express_checkout_in_payment_methods_enabled(): bool {
		return WC_Payments_Features::is_dynamic_checkout_place_order_button_enabled()
			&& 'yes' === $this->get_option( 'express_checkout_in_payment_methods' );
	}

	/**
	 * Check if account is eligible for card present.
	 *
	 * @return bool
	 */
	public function is_card_present_eligible(): bool {
		try {
			return $this->account->is_card_present_eligible();
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account card present eligible. ' . $e );
			return false;
		}
	}

	/**
	 * Check if account is eligible for card testing protection.
	 *
	 * @return bool
	 */
	public function is_card_testing_protection_eligible(): bool {
		try {
			return $this->account->is_card_testing_protection_eligible();
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account card testing protection eligible. ' . $e );
			return false;
		}
	}

	/**
	 * Checks if the account country is compatible with the current currency.
	 *
	 * @return bool Whether the currency is supported in the country set in the account.
	 */
	public function is_available_for_current_currency() {
		$supported_currencies = $this->account->get_account_customer_supported_currencies();
		$current_currency     = strtolower( get_woocommerce_currency() );

		if ( count( $supported_currencies ) === 0 ) {
			// If we don't have info related to the supported currencies
			// of the country, we won't disable the gateway.
			return true;
		}

		return in_array( $current_currency, $supported_currencies, true );
	}

	/**
	 * Admin Panel Options.
	 */
	public function admin_options() {
		/**
		 * Fires so notices can be added to the WooPayments settings page.
		 *
		 * @since 2.1.0
		 */
		do_action( 'woocommerce_woocommerce_payments_admin_notices' );

		$this->output_payments_settings_screen();
	}

	/**
	 * Generates markup for the settings screen.
	 */
	public function output_payments_settings_screen() {
		// hiding the save button because the react container has its own.
		global $hide_save_button;
		$hide_save_button = true;

		// to ensure the WC Core script that prompts the "unsaved changes" dialog appears.
		// that script interferes with merchant actions.
		wp_dequeue_script( 'woocommerce_settings' );

		$method_title = 'WooPayments';
		$return_url   = 'admin.php?page=wc-settings&tab=checkout';
		if ( ! empty( $_GET['method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			// Override the title and return url for method-specific pages in WooPayments settings.
			$method     = sanitize_text_field( wp_unslash( $_GET['method'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$return_url = 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments';

			switch ( $method ) {
				case 'payment_request':
					$method_title = 'Apple Pay / Google Pay';
					break;
				case 'woopay':
					$method_title = 'WooPay';
					break;
				case 'amazon_pay':
					$method_title = 'Amazon Pay';
					break;
			}
		}

		if ( function_exists( 'wc_back_header' ) ) {
			wc_back_header( $method_title, __( 'Return to payments', 'woocommerce-payments' ), $return_url );
		} else {
			// Until the wc_back_header function is available (WC Core 9.9) use the current available version.
			echo '<h2>';
			echo esc_html( $method_title );
			wc_back_link( __( 'Return to payments', 'woocommerce-payments' ), $return_url );
			echo '</h2>';
		}

		if ( ! empty( $_GET['method'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div
				id="wcpay-express-checkout-settings-container"
				data-method-id="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET['method'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>"
			></div>
<?php else : ?>
			<div id="wcpay-account-settings-container"></div>
			<?php
		endif;
	}

	/**
	 * Displays the save to account checkbox.
	 *
	 * @param bool $force_checked True if the checkbox must be forced to "checked" state (and invisible).
	 */
	public function save_payment_method_checkbox( $force_checked = false ) {
		$id          = 'wc-' . $this->id . '-new-payment-method';
		$should_hide = $force_checked || $this->should_use_stripe_platform_on_checkout_page();
		?>
		<div <?php echo $should_hide ? 'style="display:none;"' : ''; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */ ?>>
			<p class="form-row woocommerce-SavedPaymentMethods-saveNew">
				<input id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $id ); ?>" type="checkbox" value="true" style="width:auto; vertical-align: middle; position: relative; bottom: 1px;" <?php echo $force_checked ? 'checked' : ''; /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */ ?> />
				<label for="<?php echo esc_attr( $id ); ?>" style="display:inline;">
					<?php
					/**
					 * Filters the text shown next to the "save payment method" checkbox at checkout.
					 *
					 * @since 1.3.0
					 *
					 * @param string $text The save-to-account checkbox label text.
					 */
					echo esc_html( apply_filters( 'wc_payments_save_to_account_text', __( 'Save payment information to my account for future purchases.', 'woocommerce-payments' ) ) );
					?>
				</label>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether we should use the platform account to initialize Stripe on the checkout page.
	 *
	 * @return bool
	 */
	public function should_use_stripe_platform_on_checkout_page() {
		if ( 'card' !== $this->stripe_id ) {
			return false;
		}

		if (
			WC_Payments_Features::is_woopay_eligible() &&
			'yes' === $this->get_option( 'platform_checkout', 'no' ) &&
			( is_checkout() || has_block( 'woocommerce/checkout' ) ) &&
			! is_wc_endpoint_url( 'order-pay' ) &&
			WC()->cart instanceof WC_Cart &&
			! WC()->cart->is_empty() &&
			WC()->cart->needs_payment()
		) {
			return true;
		}

		return false;
	}

	/**
	 * Process the payment for a given order.
	 *
	 * @param int $order_id Order ID to process the payment for.
	 *
	 * @return array|null An array with result of payment and redirect URL, or nothing.
	 * @throws Exception Error processing the payment.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		// A subscription only reaches the gateway to change its payment method; refuse any other pay-for-order
		// request for one. Returned as a failure, not thrown, so the catch can't set the subscription to failed.
		if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) && ! $this->is_changing_payment_method_for_subscription() ) {
			Logger::error( sprintf( 'Refused to process a payment for subscription #%d outside of the change payment method flow.', $order->get_id() ) );
			wc_add_notice( __( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ), 'error' );

			return [
				'result'   => 'fail',
				'redirect' => '',
			];
		}

		$is_request_composed_by_woopay = $this->is_request_composed_by_woopay();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$is_woopay_preflight_check = ! empty( $_POST['is-woopay-preflight-check'] ) && $is_request_composed_by_woopay;

		// Not thrown, so the order keeps its status: a failed renewal order puts its subscription on hold. The Store API
		// turns the notice into its error message, which the block checkout, express checkout and WooPay show.
		$subscription_in_another_currency = $this->get_subscription_in_another_currency( $order, $is_woopay_preflight_check );

		/**
		 * Filters whether WooPayments refuses to pay a renewal or resubscribe order in another currency than its
		 * subscription. Applied only when the currencies differ.
		 *
		 * Return false when a currency switcher converts renewal and resubscribe carts into the shopper's currency.
		 *
		 * @since 11.4.0
		 *
		 * @param bool            $refuse       Whether to refuse the payment. Default true.
		 * @param WC_Order        $order        The order being paid.
		 * @param WC_Subscription $subscription The subscription in another currency than the order.
		 */
		if ( $subscription_in_another_currency && false !== apply_filters( 'wcpay_refuse_subscription_payment_in_another_currency', true, $order, $subscription_in_another_currency ) ) {
			Logger::error(
				sprintf(
					'Refused to process a payment for order #%1$d in %2$s: subscription #%3$d is in %4$s.',
					$order->get_id(),
					$order->get_currency(),
					$subscription_in_another_currency->get_id(),
					$subscription_in_another_currency->get_currency()
				)
			);
			$order->add_order_note(
				sprintf(
					/* translators: 1: the order's currency code, 2: the subscription's currency code */
					__( 'WooPayments did not process this payment: the order is in %1$s, but its subscription is in %2$s.', 'woocommerce-payments' ),
					$order->get_currency(),
					$subscription_in_another_currency->get_currency()
				)
			);
			wc_add_notice( __( 'This order uses a different currency from your subscription. Please contact the store for help completing your payment.', 'woocommerce-payments' ), 'error' );

			return [
				'result'   => 'failure',
				'redirect' => '',
			];
		}

		// A card change passes the subscription itself. It lasts for years, so its declines count in the session only.
		$rate_limited_order = function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ? null : $order;

		// A subscription keeps the intent of its last successful card change, and nothing clears it. Remember
		// which intent is attached before this attempt so the catch block can tell that earlier succeeded
		// intent from one this attempt actually created.
		$previous_intent_id = '';

		try {
			$previous_intent_id = $this->order_service->get_intent_id_for_order( $order );

			// Reject an unverified dry run instead of turning it into a payment attempt.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! empty( $_POST['is-woopay-preflight-check'] ) && ! $is_request_composed_by_woopay ) {
				throw new Process_Payment_Exception(
					__( "We're not able to verify this WooPay preflight request. Please try again.", 'woocommerce-payments' ),
					'wcpay_invalid_woopay_preflight'
				);
			}

			// Check if session exists and we're currently not processing a WooPay request before
			// instantiating `Fraud_Prevention_Service`.
			//
			// This asks for proof that WooPay composed the request. A Cart-Token or the
			// User-Agent is not that: any visitor can send both for their own cart, and turning
			// card-testing protection off is not something a shopper should be able to ask for
			// by sending a header. WooPay seals that proof in the vouch envelope or, for a store
			// the platform keeps on the signed path, signs the request instead of sending one.
			if ( WC()->session && ! $is_request_composed_by_woopay ) {
				$fraud_prevention_service = Fraud_Prevention_Service::get_instance();
				$fraud_token              = isset( $_POST['wcpay-fraud-prevention-token'] ) ? wc_clean( wp_unslash( $_POST['wcpay-fraud-prevention-token'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				if ( $fraud_prevention_service->is_enabled() && ! $fraud_prevention_service->verify_token( $fraud_token ) ) {
					throw new Fraud_Prevention_Enabled_Exception(
						__( "We're not able to process this payment. Please refresh the page and try again.", 'woocommerce-payments' ),
						'fraud_prevention_enabled'
					);
				}
			}

			// Reserves an attempt: bump() keeps it for a decline, and the `finally` below releases it otherwise. If the
			// request exits first, as a card change that needs 3DS does, the limiter releases it at shutdown.
			if ( $this->failed_transaction_rate_limiter->is_limited_or_reserve( $rate_limited_order ) ) {
				throw new Rate_Limiter_Enabled_Exception(
					__( 'Your payment was not processed.', 'woocommerce-payments' ),
					'rate_limiter_enabled'
				);
			}

			// The request is a preflight check from WooPay.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! empty( $_POST['is-woopay-preflight-check'] ) ) {
				// Set the order status to "pending payment".
				$order->update_status( 'pending' );

				// Bail out with success so we don't process the payment now,
				// but still let WooPay continue with the payment processing.
				return [
					'result'   => 'success',
					'redirect' => '',
				];
			}

			// WooCommerce keeps copying the cart into a checkout-draft order, so its total could change
			// after the intent is created. Core's checkout moves drafts to pending first; pay-for-order doesn't.
			if ( $order->has_status( 'checkout-draft' ) ) {
				$order->update_status( Order_Status::PENDING );
			}

			$check_session_order = $this->duplicate_payment_prevention_service->check_against_session_processing_order( $order );
			if ( is_array( $check_session_order ) ) {
				return $check_session_order;
			}
			$this->duplicate_payment_prevention_service->maybe_update_session_processing_order( $order_id );

			$check_existing_intention = $this->duplicate_payment_prevention_service->check_payment_intent_attached_to_order_succeeded( $order );
			if ( is_array( $check_existing_intention ) ) {
				return $check_existing_intention;
			}

			// Runs after the intent check so that a reachable intent still produces the richer
			// response, including the amount mismatch message. This catches the same-order
			// resubmission when that check returns empty-handed.
			$check_order_paid = $this->duplicate_payment_prevention_service->check_order_already_paid( $order );
			if ( is_array( $check_order_paid ) ) {
				return $check_order_paid;
			}

			$this->update_woopay_order_flag( $order, $is_request_composed_by_woopay );
			$this->maybe_log_ignored_payment_method();
			$payment_information = $this->prepare_payment_information( $order );

			// The saved token is looked up by the posted payment method, which the Store API takes from the
			// shopper's payment_data (see get_posted_payment_method()), so it may belong to another gateway.
			$token = $payment_information->get_payment_token();
			if ( null !== $token && $token->get_gateway_id() !== $this->id ) {
				Logger::warning(
					sprintf(
						'Refusing a saved token of the %s gateway on the %s gateway (order #%d).',
						$token->get_gateway_id(),
						$this->id,
						$order->get_id()
					)
				);
				throw new Process_Payment_Exception(
					__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
					'payment_token_gateway_mismatch'
				);
			}

			return $this->process_payment_for_order( WC()->cart, $payment_information );
		} catch ( Exception $e ) {
			// Log the exception.
			Logger::exception( 'Error occurred during the payment process.', $e );

			// Defense in depth: when the payment intent already succeeded, a
			// downstream exception (e.g. third-party plugin throwing from
			// woocommerce_reduce_order_stock, woocommerce_payment_complete, or
			// woocommerce_order_status_processing) must not flip the order to
			// Failed or surface a failure to the customer who has already been
			// charged. Preserve the post-payment order status, record a
			// diagnostic note, and complete the checkout normally.
			//
			// A subscription's card change runs against the subscription, which keeps the succeeded intent of
			// an earlier change. That stored status describes this attempt only when this attempt attached a
			// new intent; a declined change throws before attaching one, leaving the intent id unchanged.
			$is_earlier_card_change_intent = $this->is_changing_payment_method_for_subscription( $order )
				&& $previous_intent_id === $this->order_service->get_intent_id_for_order( $order );

			if ( ! $is_earlier_card_change_intent && Intent_Status::SUCCEEDED === $this->order_service->get_intention_status_for_order( $order ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: error message from the downstream exception */
						__( 'Payment succeeded, but a downstream error occurred during post-payment processing: %s. Order status preserved.', 'woocommerce-payments' ),
						esc_html( $e->getMessage() )
					)
				);

				Logger::warning(
					sprintf(
						'Payment intent already succeeded; downstream %s on order #%d suppressed to preserve order status.',
						get_class( $e ),
						$order->get_id()
					)
				);

				return [
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				];
			}

			// We set this variable to be used in following checks.
			$blocked_by_fraud_rules = $this->is_blocked_by_fraud_rules( $e );

			/**
			 * Fires when an order fails during payment processing.
			 *
			 * @since 5.8.0
			 *
			 * @param WC_Order  $order The order that failed.
			 * @param Exception $e     The exception thrown during payment processing.
			 */
			do_action( 'woocommerce_payments_order_failed', $order, $e );

			/**
			 * TODO: Determine how to do this update with Order_Service.
			 * It seems that the status only needs to change in certain instances, and within those instances the intent
			 * information is not added to the order, as shown by tests.
			 */
			$is_changing_subscription_payment_method = $this->is_changing_payment_method_for_subscription( $order ) || ( ! empty( $payment_information ) && $payment_information->is_changing_payment_method_for_subscription() );
			if ( $e instanceof Process_Payment_Exception && 'duplicate_payment_amount_mismatch' === $e->get_error_code() ) {
				$order->update_status( Order_Status::FAILED, $e->getMessage() );
			} elseif ( ! $blocked_by_fraud_rules && ! $is_changing_subscription_payment_method ) {
				// A subscription has no failed status: WooCommerce would store it as pending, which stops its renewals.
				$order->update_status( Order_Status::FAILED );
			}

			// Store the intent ID on failed orders too, so a declined transaction stays traceable
			// and matchable by webhooks — mirroring successful payments.
			if ( $e instanceof API_Exception && ! empty( $e->get_intent_id() ) ) {
				// A declined change leaves the subscription on its current payment method, which the details describe.
				if ( ! $is_changing_subscription_payment_method ) {
					// A token's payment method is saved only once the intent returns, so the stored one is older.
					if ( ! empty( $payment_information ) && $payment_information->is_using_confirmation_token() ) {
						$order->delete_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_ID_META_KEY );
					}
					$this->order_service->remove_payment_method_details_for_new_intent( $order, $e->get_intent_id() );
				}
				$this->order_service->set_intent_id_for_order( $order, $e->get_intent_id() );
			}

			if ( $e instanceof API_Exception && $this->should_bump_rate_limiter( $e->get_error_code() ) ) {
				$this->failed_transaction_rate_limiter->bump( $rate_limited_order );
			}

			// The server rejects an express checkout confirmation token minted without setup_future_usage
			// when this payment saves the card.
			if ( $e instanceof API_Exception && 'confirmation_token_setup_future_usage_mismatch' === $e->get_error_code() ) {
				Logger::error(
					sprintf(
						'Order %s: the express checkout token and the payment disagree about saving the card. '
						. 'If a plugin other than WooCommerce Subscriptions saves cards, return \'off_session\' '
						. 'from the wcpay_express_checkout_setup_future_usage filter.',
						$order_id
					)
				);
			}

			if ( $blocked_by_fraud_rules ) {
				$ruleset_results = [];
				if ( $e instanceof Blocked_By_Fraud_Rules_Exception ) {
					$ruleset_results = $e->get_ruleset_results();
				} elseif ( $e instanceof API_Exception && $this->is_blocked_by_avs_verification_fraud_rule( $e->get_error_code(), $e->get_error_type() ) ) {
					// AVS blocks surface as a Stripe card error rather than a rule engine outcome,
					// so no ruleset results accompany them; the fired rule is still known here.
					$ruleset_results = [ Fraud_Risk_Tools::RULE_AVS_VERIFICATION => Fraud_Rule::FRAUD_OUTCOME_BLOCK ];
				}
				// AVS/Stripe-declined blocks carry a real (failed) intent id; passing it makes each
				// blocked attempt's order note link to its own transaction instead of the order's
				// latest one. Rule engine blocks fire before an intent exists, so this stays empty.
				$blocked_intent_id = ( $e instanceof API_Exception && ! empty( $e->get_intent_id() ) ) ? $e->get_intent_id() : '';
				$this->order_service->mark_order_blocked_for_fraud( $order, $blocked_intent_id, Intent_Status::CANCELED, $ruleset_results );
			} elseif ( ! empty( $payment_information ) ) {
				/**
				 * TODO: Move the contents of this else into the Order_Service.
				 */
				/* translators: %1: the failed payment amount, %2: error message  */
				$error_message = __(
					'A payment of %1$s <strong>failed</strong> to complete with the following message: <code>%2$s</code>.',
					'woocommerce-payments'
				);

				$error_details = esc_html( rtrim( $e->getMessage(), '.' ) );
				if ( $e instanceof API_Merchant_Exception ) {
					$error_details = $error_details . '. ' . esc_html( rtrim( $e->get_merchant_message(), '.' ) );
				}

				if ( $e instanceof API_Exception && 'card_error' === $e->get_error_type() ) {
					// If the payment failed with a 'card_error' API exception, initialize the fraud meta box
					// type with ALLOW, because fraud checks are passed, and the payment returned a "card error".
					$this->order_service->set_fraud_meta_box_type_for_order( $order, Fraud_Meta_Box_Type::ALLOW );

					if ( 'incorrect_zip' === $e->get_error_code() ) {
						/* translators: %1: the failed payment amount, %2: error message  */
						$error_message = __(
							'A payment of %1$s <strong>failed</strong>. %2$s',
							'woocommerce-payments'
						);

						$error_details = __(
							'We couldn’t verify the postal code in the billing address. If the issue persists, suggest the customer to reach out to the card issuing bank.',
							'woocommerce-payments'
						);
					}
				}

				$note = sprintf(
					WC_Payments_Utils::esc_interpolated_html(
						$error_message,
						[
							'strong' => '<strong>',
							'code'   => '<code>',
						]
					),
					WC_Payments_Explicit_Price_Formatter::get_explicit_price( wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ), $order ),
					$error_details
				);

				$order->add_order_note( $note );
			}

			if ( $e instanceof Process_Payment_Exception && 'rate_limiter_enabled' === $e->get_error_code() ) {
				/**
				 * TODO: Move the contents of this into the Order_Service.
				 */
				$note = sprintf(
					WC_Payments_Utils::esc_interpolated_html(
						/* translators: %1: the failed payment amount */
						__(
							'A payment of %1$s <strong>failed</strong> to complete because of too many failed transactions. A rate limiter was enabled for the user to prevent more attempts temporarily.',
							'woocommerce-payments'
						),
						[
							'strong' => '<strong>',
						]
					),
					WC_Payments_Explicit_Price_Formatter::get_explicit_price( wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ), $order )
				);
				$order->add_order_note( $note );
			}

			// This allows WC to check if WP_DEBUG mode is enabled before returning previous Exception and expose Exception class name to frontend.
			add_filter( 'woocommerce_return_previous_exceptions', '__return_true' );
			wc_add_notice( wp_strip_all_tags( WC_Payments_Utils::get_filtered_error_message( $e, $blocked_by_fraud_rules ) ), 'error' );
			/**
			 * Fires after a payment error so the result can be updated.
			 *
			 * @since 10.4.0
			 *
			 * @param Exception $e     The exception thrown during payment processing.
			 * @param WC_Order  $order The order being processed.
			 */
			do_action( 'wcpay_update_payment_result_on_error', $e, $order );

			return [
				'result'   => 'fail',
				'redirect' => '',
			];
		} finally {
			if ( $this->failed_transaction_rate_limiter ) {
				$this->failed_transaction_rate_limiter->release();
			}
		}
	}

	/**
	 * Prepares the payment information object.
	 *
	 * @param WC_Order $order The order whose payment will be processed.
	 * @return Payment_Information An object, which describes the payment.
	 */
	protected function prepare_payment_information( $order ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information = Payment_Information::from_payment_request( $_POST, $order, Payment_Type::SINGLE(), Payment_Initiated_By::CUSTOMER(), $this->get_capture_type(), $this->get_payment_method_to_use_for_intent() );
		$payment_information = $this->maybe_prepare_subscription_payment_information( $payment_information, $order->get_id() );

		if ( ! empty( $_POST[ 'wc-' . static::GATEWAY_ID . '-new-payment-method' ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			// During normal orders the payment method is saved when the customer enters a new one and chooses to save it.
			$payment_information->must_save_payment_method_to_store();
		}

		if ( $this->woopay_util->should_save_platform_customer() ) {
			/**
			 * Fires when the customer opts to save their account with WooPay.
			 *
			 * @since 5.9.0
			 */
			do_action( 'woocommerce_payments_save_user_in_woopay' );
			$payment_information->must_save_payment_method_to_platform();
		}

		return $payment_information;
	}

	/**
	 * Update the customer details with the incoming order data, in a CRON job.
	 *
	 * Checkout calls this for WooPay orders only. For every other order, the update runs in the
	 * `wcpay_update_customer_from_order` job (see update_customer_from_order()), which does not call this method.
	 *
	 * @param \WC_Order $order        WC order id.
	 * @param string    $customer_id  The customer id to update details for.
	 * @param bool      $is_test_mode Whether to run the CRON job in test mode.
	 * @param bool      $is_woopay    Whether CRON job was queued from WooPay.
	 */
	public function update_customer_with_order_data( $order, $customer_id, $is_test_mode = false, $is_woopay = false ) {
		// Since this CRON job may have been created in test_mode, when the CRON job runs, it
		// may lose the test_mode context. So, instead, we pass that context when creating
		// the CRON job and apply the context here.
		$apply_test_mode_context = function () use ( $is_test_mode ) {
			return $is_test_mode;
		};
		add_filter( 'wcpay_test_mode', $apply_test_mode_context );

		$user = $order->get_user();
		if ( false === $user ) {
			$user = wp_get_current_user();
		}

		// Since this function will run in a CRON job, "wp_get_current_user()" will default
		// to user with ID of 0. So, instead, we replace it with the user from the $order,
		// when updating a WooPay user.
		$apply_order_user_email = function ( $params ) use ( $user, $is_woopay ) {
			if ( $is_woopay ) {
				$params['email'] = $user->user_email;
			}

			return $params;
		};
		add_filter( 'wcpay_api_request_params', $apply_order_user_email, 20, 1 );

		// Update the existing customer with the current order details.
		$customer_data = WC_Payments_Customer_Service::map_customer_data( $order, new WC_Customer( $user->ID ) );
		$this->customer_service->update_customer_for_user( $customer_id, $user, $customer_data );
	}

	/**
	 * Sets up a handler to add error details to the payment result.
	 * Registers an action to handle 'wcpay_update_payment_result_on_error',
	 * using the payment result object from 'woocommerce_rest_checkout_process_payment_with_context'.
	 *
	 * @param PaymentContext $context The payment context.
	 * @param PaymentResult  $result  The payment result, passed by reference.
	 */
	public function setup_payment_error_handler( PaymentContext $context, PaymentResult &$result ) {
		add_action(
			'wcpay_update_payment_result_on_error',
			function ( $error ) use ( &$result ) {
				$result->set_payment_details(
					array_merge(
						$result->payment_details,
						[ 'errorMessage' => wp_strip_all_tags( WC_Payments_Utils::get_filtered_error_message( $error ) ) ]
					)
				);
			}
		);
	}

	/**
	 * Manages customer details held on WCPay server for WordPress user associated with an order.
	 *
	 * @param WC_Order $order   WC Order object.
	 * @param array    $options Additional options to apply.
	 *
	 * @return array First element is the new or updated WordPress user, the second element is the WCPay customer ID.
	 */
	protected function manage_customer_details_for_order( $order, $options = [] ) {
		$user = $order->get_user();
		if ( false === $user ) {
			$user = wp_get_current_user();
		}

		// Determine the customer making the payment, create one if we don't have one already.
		$customer_id = $this->customer_service->get_customer_id_by_user_id( $user->ID );

		if ( null === $customer_id ) {
			$customer_data = WC_Payments_Customer_Service::map_customer_data( $order, new WC_Customer( $user->ID ) );
			// Create a new customer.
			$customer_id = $this->customer_service->create_customer_for_user( $user, $customer_data );
		} elseif ( empty( $options['is_changing_payment_method_for_subscription'] ) ) {
			// A subscription carries the billing details from when it was created, which can be years
			// behind whatever the customer last gave us elsewhere. Swapping the payment method isn't a
			// signal that those details changed, so refreshing from them here risks overwriting fresher
			// data with stale data — we leave the existing customer untouched in that case.

			$is_woopay = (bool) ( $options['is_woopay'] ?? false );

			add_action(
				'shutdown',
				function () use ( $user, $order, $is_woopay ) {
					try {
						// Read after checkout, so a customer that the missing-customer recovery recreated gets the update.
						$customer_id = $this->customer_service->get_customer_id_by_user_id( $user->ID );
						if ( null === $customer_id ) {
							return;
						}

						$is_test_mode = WC_Payments::mode()->is_test();

						// A WooPay update depends on this request's WooPay session (mode, shopper), so it runs here.
						if ( $is_woopay ) {
							$this->update_customer_with_order_data( $order, $customer_id, $is_test_mode, true );
							return;
						}

						// The response ends only after the `shutdown` callbacks return, so this callback only queues
						// the update. The job gets the exact customer and mode that checkout used.
						$this->action_scheduler_service->schedule_job(
							time(),
							self::UPDATE_CUSTOMER_FROM_ORDER,
							[
								'order_id'     => $order->get_id(),
								'customer_id'  => $customer_id,
								'user_id'      => $user->ID,
								'is_test_mode' => $is_test_mode,
							]
						);
					} catch ( \Exception $e ) {
						Logger::error( 'Failed to update customer during shutdown: ' . $e->getMessage() );
					}
				}
			);
		}

		return [ $user, $customer_id ];
	}

	/**
	 * Update the customer with an order's details, in the job that checkout queues for a returning customer.
	 *
	 * @param int   $order_id     WC order id.
	 * @param mixed $customer_id  The customer ID checkout used for the order; any hook caller can pass anything.
	 * @param int   $user_id      The user checkout resolved for the order (0 for a guest).
	 * @param bool  $is_test_mode Whether the order was paid in test mode.
	 */
	public function update_customer_from_order( $order_id, $customer_id, $user_id = 0, $is_test_mode = false ) {
		$order   = wc_get_order( $order_id );
		$user_id = (int) $user_id;
		if ( ! $order instanceof WC_Order || ! is_string( $customer_id ) || '' === $customer_id ) {
			return;
		}

		// The customer belongs to the account of the mode checkout used, and requests go out in the store's mode.
		if ( WC_Payments::mode()->is_test() !== (bool) $is_test_mode ) {
			Logger::info( "Skipped the customer update for order {$order_id}: the store changed modes after checkout." );
			return;
		}

		// The user was deleted, or their customer was replaced after checkout (for example, recreated because it
		// went missing on the server).
		if ( 0 < $user_id && $this->customer_service->get_customer_id_by_user_id( $user_id ) !== $customer_id ) {
			Logger::info( "Skipped the customer update for order {$order_id}: the user or their customer changed after checkout." );
			return;
		}

		// Describe the shopper checkout resolved (nobody for a guest), not whoever the job runner is logged in as.
		$customer_data = WC_Payments_Customer_Service::map_customer_data( $order, new WC_Customer( $user_id ) );

		try {
			// Never recreate a missing customer here (the only use of the user argument): checkout recovers one when it
			// sends an intent, and a late recovery would replace a newer customer mapping (or, for a guest, create a
			// customer nobody uses). After an order with no intent, the next paid checkout recovers it.
			$this->customer_service->update_customer_for_user( $customer_id, null, $customer_data, false );
		} catch ( \Exception $e ) {
			Logger::error( 'Failed to update customer with order data: ' . $e->getMessage() );
		}
	}

	/**
	 * Update the saved payment method information with checkout values, in a CRON job.
	 *
	 * @param string $payment_method The payment method to update.
	 * @param int    $order_id       WC order id.
	 * @param bool   $is_test_mode   Whether to run the CRON job in test mode.
	 */
	public function update_saved_payment_method( $payment_method, $order_id, $is_test_mode = false ) {
		// Since this CRON job may have been created in test_mode, when the CRON job runs, it
		// may lose the test_mode context. So, instead, we pass that context when creating
		// the CRON job and apply the context here.
		$apply_test_mode_context = function () use ( $is_test_mode ) {
			return $is_test_mode;
		};
		add_filter( 'wcpay_test_mode', $apply_test_mode_context );

		$order = wc_get_order( $order_id );

		try {
			$this->customer_service->update_payment_method_with_billing_details_from_order( $payment_method, $order );
		} catch ( Exception $e ) {
			// If updating the payment method fails, log the error message.
			Logger::log( 'Error when updating saved payment method: ' . $e->getMessage() );
		}
	}

	/**
	 * The WooPay intent the checkout request posts, if any.
	 *
	 * @return string The intent ID, or an empty string when the request posts none, or posts something other than a string.
	 */
	private function get_posted_woopay_intent_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$posted_intent = wp_unslash( $_POST['platform-checkout-intent'] ?? '' );

		return is_string( $posted_intent ) ? WooPay_Utilities::sanitize_intent_id( $posted_intent ) : '';
	}

	/**
	 * Process the payment for a given order.
	 *
	 * @param WC_Cart|null              $cart Cart.
	 * @param WCPay\Payment_Information $payment_information Payment info.
	 * @param bool                      $scheduled_subscription_payment Used to determinate is scheduled subscription payment to add more fields into API request.
	 *
	 * @return array|null An array with result of payment and redirect URL, or nothing.
	 * @throws API_Exception
	 * @throws Exception When amount too small.
	 * @throws Invalid_Address_Exception
	 * @throws Order_Not_Found_Exception
	 * @throws Order_ID_Mismatch_Exception When the payment intent could not be authenticated.
	 * @throws \WCPay\Core\Exceptions\Server\Request\Extend_Request_Exception When request class filter filed to extend request class because of incompatibility.
	 * @throws \WCPay\Core\Exceptions\Server\Request\Immutable_Parameter_Exception When immutable parameter gets changed in request class.
	 * @throws \WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception When you send incorrect request value via setters.
	 */
	public function process_payment_for_order( $cart, $payment_information, $scheduled_subscription_payment = false ) {
		$order                                       = $payment_information->get_order();
		$save_payment_method_to_store                = $payment_information->should_save_payment_method_to_store();
		$is_changing_payment_method_for_subscription = $payment_information->is_changing_payment_method_for_subscription();

		$order_id = $order->get_id();
		$amount   = $order->get_total();
		$metadata = $this->get_metadata_from_order( $order, $payment_information->get_payment_type() );

		$customer_details_options = [
			'is_woopay'                                   => filter_var( $metadata['paid_on_woopay'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			'is_changing_payment_method_for_subscription' => $is_changing_payment_method_for_subscription,
		];

		if ( $payment_information->get_customer_id() ) {
			$user = $order->get_user();
			if ( false === $user ) {
				$user = wp_get_current_user();
			}
			$customer_id = $payment_information->get_customer_id();
		} else {
			list( $user, $customer_id ) = $this->manage_customer_details_for_order( $order, $customer_details_options );
		}

		$intent_failed  = false;
		$payment_needed = $amount > 0;

		// If an error happened during the payment setup in the client it will be saved in the payment information so we can throw
		// the error here and follow the standard failed order flow. This must happen before writing to order meta to avoid
		// persisting the error sentinel string as _payment_method_id.
		$error = $payment_information->get_error();
		if ( ! is_null( $error ) ) {
			throw new \Exception( $error->get_error_message() );
		}

		// Before the setters below, so their save persists it: the takeover cleanup reads the mode as the sign
		// of a new WooPayments attempt.
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION );
		$this->order_service->set_payment_mode_for_order( $order );

		// Make sure that we attach the payment method and the customer ID to the order meta data.
		// Note: For confirmation tokens (ctoken_*), we don't store them here as they are not valid
		// payment method IDs. The real payment method ID will be stored after intent creation.
		$payment_method = $payment_information->get_payment_method();
		if ( ! $payment_information->is_using_confirmation_token() ) {
			$this->order_service->set_payment_method_id_for_order( $order, $payment_method );
		}
		$this->order_service->set_customer_id_for_order( $order, $customer_id );

		/**
		 * Filters whether the order payment can be confirmed without a payment intent.
		 *
		 * In case amount is 0 and we're not saving the payment method, we won't be using intents and can confirm the order payment.
		 *
		 * @since 4.7.0
		 *
		 * @param bool $confirm_without_payment_intent Whether to confirm without a payment intent.
		 */
		if ( apply_filters( 'wcpay_confirm_without_payment_intent', ! $payment_needed && ! $save_payment_method_to_store ) ) {
			// No intent/charge is created on this path (e.g. a $0 free trial paid with an already-saved card),
			// so source the card details from the payment method to brand the order title + card meta instead
			// of a generic "Card". Set BEFORE payment_complete(), which fires the order email. Link keeps its
			// own title in the block below. WOOPMNT-2882.
			$zero_amount_token      = $payment_information->is_using_saved_payment_method() ? $payment_information->get_payment_token() : null;
			$zero_amount_pm_details = $zero_amount_token instanceof \WC_Payment_Token_WCPay_Link
				? false
				: $this->get_confirmed_payment_method_details( $payment_information->get_payment_method() );
			if ( $zero_amount_pm_details ) {
				$this->set_payment_method_title_for_order( $order, $zero_amount_pm_details['type'], $zero_amount_pm_details );
				$this->store_card_details_meta_for_order( $order, $zero_amount_pm_details['type'], $zero_amount_pm_details );
			}

			// A card change on a subscription saves the card without completing anything.
			if ( ! ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) ) {
				$order->payment_complete();
			}

			if ( $payment_information->is_using_saved_payment_method() ) {
				// We need to make sure the saved payment method is saved to the order so we can
				// charge the payment method for a future payment.
				$this->add_token_to_order( $order, $payment_information->get_payment_token() );
				// If we are not hitting the API for the intent, we need to update the saved payment method ourselves.
				$this->action_scheduler_service->schedule_job(
					time(),
					self::UPDATE_SAVED_PAYMENT_METHOD,
					[
						'payment_method' => $payment_information->get_payment_method(),
						'order_id'       => $order->get_id(),
						'is_test_mode'   => WC_Payments::mode()->is_test(),
					]
				);
			}

			if ( $is_changing_payment_method_for_subscription && $payment_information->is_using_saved_payment_method() ) {
				$payment_token = $payment_information->get_payment_token();

				if ( $payment_token instanceof \WC_Payment_Token_WCPay_Link ) {
					$note = sprintf(
						WC_Payments_Utils::esc_interpolated_html(
							/* translators: %1$s: Link brand name (Link or Onelink), %2$s: redacted email address for the Link payment method */
							__( 'Payment method is changed to: <strong>%1$s ending in %2$s</strong>.', 'woocommerce-payments' ),
							[
								'strong' => '<strong>',
							]
						),
						LinkDefinition::get_title( $this->get_account_country() ),
						$payment_token->get_redacted_email()
					);
				} else {
					$note = sprintf(
						WC_Payments_Utils::esc_interpolated_html(
							/* translators: %1$s: the last 4 digit of the credit card */
							__( 'Payment method is changed to: <strong>Credit card ending in %1$s</strong>.', 'woocommerce-payments' ),
							[
								'strong' => '<strong>',
							]
						),
						$payment_token instanceof WC_Payment_Token_CC ? $payment_token->get_last4() : '----'
					);
				}

				$order->add_order_note( $note );

				/**
				 * Fires after the payment method for a subscription order has changed.
				 *
				 * @since 3.2.0
				 *
				 * @param WC_Order         $order         The subscription order.
				 * @param WC_Payment_Token $payment_token The new payment token.
				 */
				do_action( 'woocommerce_payments_changed_subscription_payment_method', $order, $payment_token );
			}

			if ( $payment_information->is_using_saved_payment_method() ) {
				$token_for_title = $payment_information->get_payment_token();
				if ( $token_for_title instanceof \WC_Payment_Token_WCPay_Link ) {
					$order->set_payment_method_title( LinkDefinition::get_title( $this->get_account_country() ) );
				} elseif ( ! $zero_amount_pm_details ) {
					// Keep the branded title set above when we sourced the card from the payment method;
					// otherwise fall back to a generic title. WOOPMNT-2882.
					$order->set_payment_method_title( __( 'Credit / Debit Cards', 'woocommerce-payments' ) );
				}
			} elseif ( ! $zero_amount_pm_details ) {
				$order->set_payment_method_title( __( 'Credit / Debit Cards', 'woocommerce-payments' ) );
			}
			$order->save();

			return [
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			];
		}

		if ( $payment_needed ) {
			$converted_amount = WC_Payments_Utils::prepare_amount( $amount, $order->get_currency() );
			$currency         = strtolower( $order->get_currency() );

			// Try catching the error without reaching the API.
			$minimum_amount = WC_Payments_Utils::get_cached_minimum_amount( $currency );
			if ( $minimum_amount > $converted_amount ) {
				$e = new Amount_Too_Small_Exception( 'Amount too small', $minimum_amount, $currency, 400 );
				throw new Exception( WC_Payments_Utils::get_filtered_error_message( $e ) );
			}

			if ( PHP_INT_MAX === $converted_amount ) {
				throw new Amount_Too_Large_Exception( __( 'The order total is too large to be processed.', 'woocommerce-payments' ), 400 );
			}

			$woopay_intent_id = $this->get_posted_woopay_intent_id();

			// Initializing the intent variable here to ensure we don't try to use an undeclared
			// variable later.
			$intent = null;
			if ( ! empty( $woopay_intent_id ) ) {
				// If the intent is included in the request use that intent.
				$request = Get_Intention::create( $woopay_intent_id );
				$request->set_hook_args( $order );
				$intent = $request->send();

				$intent_meta_order_id_raw = $intent->get_metadata()['order_id'] ?? '';
				$intent_meta_order_id     = is_numeric( $intent_meta_order_id_raw ) ? intval( $intent_meta_order_id_raw ) : 0;
				if ( $intent_meta_order_id !== $order_id ) {
					throw new Order_ID_Mismatch_Exception(
						sprintf(
							/* translators: %s: metadata. We do not need to translate WooPayMeta */
							esc_html( __( 'We\'re not able to process this payment. Please try again later. WooPayMeta: intent_meta_order_id: %1$s, order_id: %2$s', 'woocommerce-payments' ) ),
							esc_attr( $intent_meta_order_id ),
							esc_attr( $order_id )
						),
						'order_id_mismatch'
					);
				}
			}

			if ( empty( $intent ) ) {
				$payment_methods = $this->get_payment_method_types( $payment_information );

				$request = Create_And_Confirm_Intention::create();
				$request->set_amount( $converted_amount );
				$request->set_currency_code( $currency );
				$payment_credential = $payment_information->get_payment_method();
				if ( $payment_information->is_using_confirmation_token() ) {
					$request->set_confirmation_token( $payment_credential );
				} else {
					$request->set_payment_method( $payment_credential );
				}
				$request->set_customer( $customer_id );
				$request->set_capture_method( $payment_information->is_using_manual_capture() );
				$request->set_metadata( $metadata );
				$request->set_level3( $this->get_level3_data_from_order( $order ) );
				$request->set_off_session( $payment_information->is_merchant_initiated() );
				$request->set_payment_methods( $payment_methods );
				$request->set_cvc_confirmation( $payment_information->get_cvc_confirmation() );
				$request->set_hook_args( $payment_information );
				if ( $payment_information->is_using_saved_payment_method() ) {
					$billing_details = $this->order_service->get_billing_data_from_order( $order );

					$is_legacy_card_object = (bool) preg_match( '/^(card_|src_)/', $payment_information->get_payment_method() );

					// Not updating billing details for legacy card objects because they have a different structure and are no longer supported.
					if ( ! empty( $billing_details ) && ! $is_legacy_card_object ) {
						$request->set_payment_method_update_data( [ 'billing_details' => $billing_details ] );
					}
				}
				// Add specific payment method parameters to the request.
				$this->modify_create_intent_parameters_when_processing_payment( $request, $payment_information, $order );

				// The below if-statement ensures the support for UPE payment methods.
				if ( $this->upe_needs_redirection( $payment_methods ) ) {
					$request->set_return_url(
						wp_sanitize_redirect(
							esc_url_raw(
								add_query_arg(
									[
										'wc_payment_method' => self::GATEWAY_ID,
										'_wpnonce' => wp_create_nonce( $this->get_process_redirect_nonce_action( $order->get_id() ) ),
									],
									$this->get_return_url( $order )
								)
							)
						)
					);
				}

				// Make sure that setting fingerprint is performed after setting metadata because metadata will override any values you set before for metadata param.
				$request->set_fingerprint( $payment_information->get_fingerprint(), $order );
				if ( $save_payment_method_to_store ) {
					// Only set setup_future_usage for reusable payment methods.
					// Non-reusable payment methods (e.g., iDEAL) will be used for manual renewals and don't support setup_future_usage.
					if ( $this->payment_method->is_reusable() ) {
						$request->setup_future_usage();
					}
				}
				if ( $scheduled_subscription_payment ) {
					$mandate = $this->get_mandate_param_for_renewal_order( $order );
					if ( $mandate ) {
						$request->set_mandate( $mandate );
					}
				}

				// For Link & SEPA, we must create mandate to acknowledge that terms have been shown to customer.
				if ( $this->should_send_mandate_data( $payment_information ) ) {
					$request->set_mandate_data( $this->get_mandate_data( $order ) );
				}

				/** @var WC_Payments_API_Payment_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent = $this->send_intent_request_with_customer_recovery( $request, $order, $user, $customer_id, $payment_information );
			}

			$intent_id     = $intent->get_id();
			$status        = $intent->get_status();
			$charge        = $intent->get_charge();
			$charge_id     = $charge ? $charge->get_id() : null;
			$client_secret = $intent->get_client_secret();
			$currency      = $intent->get_currency();
			$next_action   = $intent->get_next_action();
			$processing    = $intent->get_processing();
			// We update the payment method ID server side when it's necessary to clone payment methods,
			// for example when saving a payment method to a platform customer account. When this happens
			// we need to make sure the payment method on the order matches the one on the merchant account
			// not the one on the platform account. The payment method ID is updated on the order further
			// down.
			$payment_method = $intent->get_payment_method_id() ?? $payment_method;

			if ( Intent_Status::REQUIRES_ACTION === $status && $payment_information->is_merchant_initiated() ) {
				/**
				 * Allow 3rd-party to trigger some action if needed when a payment requires action.
				 *
				 * @since 2.6.0
				 *
				 * @param WC_Order $order          The order being processed.
				 * @param string   $intent_id      The payment intent ID.
				 * @param string   $payment_method The payment method ID.
				 * @param string   $customer_id    The Stripe customer ID.
				 * @param string   $charge_id      The charge ID.
				 * @param string   $currency       The order currency.
				 */
				do_action( 'woocommerce_woocommerce_payments_payment_requires_action', $order, $intent_id, $payment_method, $customer_id, $charge_id, $currency );
				$this->order_service->mark_payment_failed( $order, $intent_id, $status, $charge_id );
			}
		} else {
			$woopay_intent_id = $this->get_posted_woopay_intent_id();

			if ( ! empty( $woopay_intent_id ) ) {
				// If the setup intent is included in the request use that intent.
				$setup_intent_request = Get_Setup_Intention::create( $woopay_intent_id );
				/** @var WC_Payments_API_Setup_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent = $setup_intent_request->send();

				$intent_metadata          = $intent->get_metadata();
				$intent_meta_order_id_raw = $intent_metadata['order_id'] ?? '';
				$intent_meta_order_id     = is_numeric( $intent_meta_order_id_raw ) ? intval( $intent_meta_order_id_raw ) : 0;

				if ( $intent_meta_order_id !== $order_id ) {
					throw new Order_ID_Mismatch_Exception(
						__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
						'order_id_mismatch'
					);
				}
			} else {
				$save_user_in_woopay = false;

				if ( $this->woopay_util->should_save_platform_customer() ) {
					$save_user_in_woopay = true;
					/**
					 * Filters the payment metadata generated from an order before it is sent to the server.
					 *
					 * @since 3.9.0
					 *
					 * @param array    $metadata The payment metadata generated from the order.
					 * @param WC_Order $order    The order the metadata was generated from.
					 */
					$metadata_from_order = apply_filters(
						'wcpay_metadata_from_order',
						[
							'customer_email' => $order->get_billing_email(),
						],
						$order
					);
					$metadata            = array_merge( (array) $metadata_from_order, (array) $metadata ); // prioritize metadata from mobile app.

					/**
					 * Fires when the customer opts to save their account with WooPay.
					 *
					 * @since 5.9.0
					 */
					do_action( 'woocommerce_payments_save_user_in_woopay' );
				}

				// For $0 orders, we need to save the payment method using a setup intent.
				$payment_credential = $payment_information->get_payment_method();

				// For confirmation tokens (e.g.: through the ECE), we must create an unconfirmed `SetupIntent`
				// and let the frontend confirm it with the confirmation token.
				// Stripe's SetupIntent API doesn't support confirmation_token with confirm=true in the same way `PaymentIntent`s do.
				if ( $payment_information->is_using_confirmation_token() ) {
					$request = Create_Setup_Intention::create();
					$request->set_customer( $customer_id );
					$request->set_payment_method_types( $this->get_payment_method_types( $payment_information ) );
					$request->set_metadata( $metadata );
					$request->assign_hook( 'wcpay_create_setup_intention_request' );
				} else {
					$request = Create_And_Confirm_Setup_Intention::create();
					$request->set_customer( $customer_id );
					$request->set_payment_method( $payment_credential );
					$request->set_metadata( $metadata );
					$request->set_fingerprint( $payment_information->get_fingerprint(), $order );
					$request->assign_hook( 'wcpay_create_and_confirm_setup_intention_request' );
					$request->set_hook_args( $payment_information, false, $save_user_in_woopay );

					if (
						Payment_Method::CARD === $this->get_selected_stripe_payment_type_id() &&
						in_array( Payment_Method::LINK, $this->get_upe_enabled_payment_method_ids(), true )
					) {
						$request->set_payment_method_types( $this->get_payment_method_types( $payment_information ) );

						if ( $this->should_send_mandate_data( $payment_information ) ) {
							$request->set_mandate_data( $this->get_mandate_data( $order ) );
						}
					}
				}

				/** @var WC_Payments_API_Setup_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent = $this->send_intent_request_with_customer_recovery( $request, $order, $user, $customer_id, $payment_information );
			}

			$intent_id     = $intent->get_id();
			$status        = $intent->get_status();
			$charge_id     = '';
			$charge        = null;
			$client_secret = $intent->get_client_secret();
			$next_action   = $intent->get_next_action();
			$processing    = [];
		}

		$is_offline_payment_method = $payment_information->is_offline_payment_method();
		if ( ! empty( $intent ) ) {
			if ( ! $intent->is_authorized() ) {
				$intent_failed = true;
			}

			// For confirmation tokens, we now have access to the real payment method ID from the intent.
			// Store it so that other code can use it for displaying payment method details.
			if ( $payment_information->is_using_confirmation_token() ) {
				$intent_payment_method_id = $intent->get_payment_method_id();
				if ( $intent_payment_method_id ) {
					$this->order_service->set_payment_method_id_for_order( $order, $intent_payment_method_id );
				}
			}

			if ( $save_payment_method_to_store && ! $intent_failed ) {
				try {
					$token = null;

					// For WooPay checkouts, we may provide a platform payment method from `$payment_information`, but we need
					// to return a connected payment method. So we should always retrieve the payment method from the intent.
					$payment_method_id = $intent->get_payment_method_id();

					// Handle orders that are paid via WooPay and contain subscriptions.
					if ( $order->get_meta( 'is_woopay' ) && function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order ) ) {

						$customer_tokens = WC_Payment_Tokens::get_customer_tokens( $order->get_user_id(), self::GATEWAY_ID );

						// Use the existing token if we already have one for the incoming payment method.
						foreach ( $customer_tokens as $saved_token ) {
							if ( $saved_token->get_token() === $payment_method_id ) {
								$token = $saved_token;
								break;
							}
						}
					}

					// Store a new token if we're not paying for a subscription in WooPay,
					// or if we are, but we didn't find a stored token for the selected payment method.
					if ( empty( $token ) ) {
						$token = $this->token_service->add_payment_method_to_user( $payment_method_id, $user );
					}
					$payment_information->set_token( $token );
				} catch ( Exception $e ) {
					// If saving the token fails, log the error message but catch the error to avoid crashing the checkout flow.
					Logger::log( 'Error when saving payment method: ' . $e->getMessage() );
				}
			}

			if ( $payment_information->is_using_saved_payment_method() ) {
				$token = $payment_information->get_payment_token();
				$this->add_token_to_order( $order, $token );

				if ( $order->get_meta( '_woopay_has_subscription' ) ) {
					$token->update_meta_data( 'is_attached_to_subscription', '1' );
					$token->save_meta_data();
				}
			}

			$needs_frontend_confirmation = (
				Intent_Status::REQUIRES_ACTION === $status
				|| Intent_Status::REQUIRES_CONFIRMATION === $status
				|| (
					// For SetupIntents with confirmation tokens, the status will be 'requires_payment_method'
					// since no payment method is attached yet (the confirmation token will be used on frontend).
					Intent_Status::REQUIRES_PAYMENT_METHOD === $status
					&& $payment_information->is_using_confirmation_token()
					&& ! $payment_needed
				)
			);

			if ( $needs_frontend_confirmation ) {
				$next_action_type = $next_action['type'] ?? null;
				if ( 'redirect_to_url' === $next_action_type && ! empty( $next_action[ $next_action_type ]['url'] ) ) {
					$response = [
						'result'   => 'success',
						'redirect' => $next_action[ $next_action_type ]['url'],
					];
				} elseif ( 'multibanco_display_details' === $next_action_type ) {
					$this->order_service->attach_multibanco_info_to_order(
						$order,
						$next_action[ $next_action_type ]['reference'],
						$next_action[ $next_action_type ]['entity'],
						$next_action[ $next_action_type ]['hosted_voucher_url'],
						$next_action[ $next_action_type ]['expires_at']
					);
				} else {
					// Build the redirect URL with the confirmation token for `SetupIntent`s requested through the ECE.
					// Format: #wcpay-confirm-{si|pi}:{orderId}:{clientSecret}:{nonce}[:{confirmationToken}].
					$redirect_hash_parts = [
						$payment_needed ? 'pi' : 'si',
						$order_id,
						$client_secret,
						wp_create_nonce( $this->get_update_order_status_nonce_action( $order_id ) ),
					];

					// For ECE SetupIntents, include the confirmation token so the frontend can
					// use it with confirmSetup() to complete the confirmation.
					if ( ! $payment_needed && $payment_information->is_using_confirmation_token() ) {
						$redirect_hash_parts[] = $payment_information->get_payment_method();
					}

					$response = [
						'result'         => 'success',
						// Include a new nonce for update_order_status to ensure the update order
						// status call works when a guest user creates an account during checkout.
						'redirect'       => '#wcpay-confirm-' . implode( ':', $redirect_hash_parts ),
						// Include the payment method ID so the Blocks integration can save cards.
						'payment_method' => $payment_information->get_payment_method(),
					];
				}
			} elseif ( $this->is_changing_payment_method_for_subscription() ) {
				// Only attempt to use WC_Subscriptions_Change_Payment_Gateway if it exists.
				if ( class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
					// Update the payment method for subscription if the payment intent is not requiring action.
					WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $order, $this->id );
				}

				if ( ! $payment_needed && Intent_Status::SUCCEEDED === $status
					&& function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
					$this->notify_subscription_payment_method_change( $order, $intent->get_payment_method_id() );
				}

				// Because this new payment does not require action/confirmation, remove this filter so that WC_Subscriptions_Change_Payment_Gateway proceeds to update all subscriptions if flagged.
				remove_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ $this, 'update_payment_method_for_subscriptions' ], 10 );
			}
		}

		$allow_update_on_success = $this->is_changing_payment_method_for_subscription() || $this->is_subscription_item_in_cart();
		$this->order_service->attach_intent_info_to_order( $order, $intent, $allow_update_on_success );
		$this->intent_charge = $charge;
		$this->attach_exchange_info_to_order( $order, $charge_id );
		if ( Intent_Status::SUCCEEDED === $status || ( Intent_Status::REQUIRES_ACTION === $status && $is_offline_payment_method ) ) {
			$this->duplicate_payment_prevention_service->remove_session_processing_order( $order->get_id() );

			// Remember the intent this session paid so the order confirmation page can recognise the
			// genuine payer without trusting query-string params. The session cannot be reconstructed
			// from a leaked order key.
			if ( WC()->session && '' !== (string) $intent_id ) {
				WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY, (string) $intent_id );
				WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY, (string) WC()->session->get_customer_id() );
			}
		}

		// Set when the wallet comes from the payment method alone, before a charge proves it paid.
		$wallet_unconfirmed = false;

		// Set the branded payment method title + card meta from the charge details BEFORE the status update.
		// update_order_status_from_intent() -> payment_complete() fires the customer order/renewal email
		// synchronously, and that email renders get_payment_method_title(); the title must already reflect the
		// real card or the email falls back to a generic "Card". Re-deriving $charge here is a no-op (it already
		// equals $intent->get_charge()), so attach_transaction_fee_to_order() below is unaffected. WOOPMNT-2882.
		if ( $payment_needed ) {
			$charge                 = $intent ? $intent->get_charge() : null;
			$payment_method_details = $charge ? $charge->get_payment_method_details() : [];
			// Get payment method type from charge details (actual payment method used).
			// Fallback to intent's method only if charge details not available.
			$payment_method_type = $payment_method_details['type'] ?? null;
			if ( ! $payment_method_type && $intent ) {
				$payment_method_type = $intent->get_payment_method_type();
				// Without a charge, as while 3DS is pending, the intent cannot say which wallet paid: its type is the
				// first option Stripe lists, alphabetically, so a Google Pay payment reads as Amazon Pay when both
				// are allowed, or as a plain card. Read the method the shopper confirmed, so a waiting, failed or
				// webhook-completed wallet order already carries the wallet's title. WOOPMNT-6783.
				// An authorized intent has paid even without a charge in the response, so its wallet is confirmed.
				$authorized = $intent->is_authorized();
				if ( ! $authorized && Payment_Method::AMAZON_PAY === $this->payment_method->get_id() ) {
					// Amazon Pay picked from the payment methods list redirects before its charge; its own gateway
					// already names the method, so it needs no lookup.
					$payment_method_details = [ 'type' => Payment_Method::AMAZON_PAY ];
					$payment_method_type    = Payment_Method::AMAZON_PAY;
					$wallet_unconfirmed     = true;
				} elseif ( $this->is_express_checkout_payment() ) {
					$confirmed_details = $this->get_confirmed_payment_method_details( $intent->get_payment_method_id() );
					if ( $confirmed_details ) {
						$payment_method_details = $confirmed_details;
						$payment_method_type    = $confirmed_details['type'];
						$wallet_unconfirmed     = ! $authorized;
					} elseif ( $this->is_express_button_payment_by_card() ) {
						// Lookup failed: Google Pay, Apple Pay and Link pay by card, never by the intent's first option.
						$payment_method_type = Payment_Method::CARD;
					}
				}
			}

			// Detect Link via the card wallet type (new payments) or saved token type (saved PM payments).
			if ( self::is_link_card_wallet( $payment_method_type, $payment_method_details )
				|| $payment_information->get_payment_token() instanceof \WC_Payment_Token_WCPay_Link ) {
				$payment_method_type = Payment_Method::LINK;
			}

			// An unconfirmed wallet's card stays off the order: a failed attempt must not describe a later payment.
			if ( ! $wallet_unconfirmed ) {
				$this->store_card_details_meta_for_order( $order, $payment_method_type, $payment_method_details );
			}
		} else {
			// $0 SetupIntent confirmations (free trials, $0 PM changes) have no charge. Source the card
			// details from the confirmed payment method so the order title + card meta reflect the real
			// card instead of a generic "Card" — this is the common free-trial path. The Link token check
			// is preserved for saved-Link payments. WOOPMNT-2882.
			$token                  = $payment_information->is_using_saved_payment_method() ? $payment_information->get_payment_token() : null;
			$payment_method_details = $this->get_confirmed_payment_method_details( $intent ? $intent->get_payment_method_id() : null );
			$payment_method_type    = $token
				? $this->get_payment_method_type_for_setup_intent( $intent, $token )
				: ( $payment_method_details ? $payment_method_details['type'] : null );

			if ( $payment_method_details ) {
				$this->store_card_details_meta_for_order( $order, $payment_method_type, $payment_method_details );
			}
		}

		if ( $wallet_unconfirmed ) {
			// Title only. The stored express type outranks a later charge's wallet, so it is saved once a charge
			// confirms the wallet; otherwise a failed attempt would label the order's next payment, by card or not.
			$this->set_payment_method_title( $order, $payment_method_type, $payment_method_details, false );
		} else {
			$this->set_payment_method_title_for_order( $order, $payment_method_type, $payment_method_details );
		}

		// A card change only saves the card, so skip payment completion on the subscription.
		if ( ! $is_changing_payment_method_for_subscription ) {
			$this->order_service->update_order_status_from_intent( $order, $intent );
		}
		$this->order_service->attach_transaction_fee_to_order( $order, $charge );

		$this->maybe_add_customer_notification_note( $order, $processing );

		if ( isset( $status ) && ( Intent_Status::REQUIRES_ACTION === $status || Intent_Status::REQUIRES_CONFIRMATION === $status ) && $this->is_changing_payment_method_for_subscription() ) {
			// Because we're filtering woocommerce_subscriptions_update_payment_via_pay_shortcode, we need to manually set this delayed update all flag here.
			if ( isset( $_POST['update_all_subscriptions_payment_method'] ) && wc_clean( wp_unslash( $_POST['update_all_subscriptions_payment_method'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$order->update_meta_data( '_delayed_update_payment_method_all', wc_clean( wp_unslash( $_POST['payment_method'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$order->save();
			}

			wp_safe_redirect( $response['redirect'] );
			exit;
		}

		if ( isset( $response ) && ! $is_offline_payment_method ) {
			return $response;
		}

		// Stock reduction is left to WooCommerce core: the status transition inside
		// update_order_status_from_intent() triggers woocommerce_order_status_* and
		// woocommerce_payment_complete, both of which run wc_maybe_reduce_stock_levels
		// with idempotency-flag protection.
		if ( isset( $cart ) ) {
			$cart->empty_cart();
		}

		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		];
	}

		/**
		 * Check for a redirect payment method on order received page or setup intent on payment methods page.
		 */
	public function maybe_process_upe_redirect() {
		if ( $this->is_payment_methods_page() ) {
			// If a payment method was added using UPE, we need to clear the cache and notify the user.
			if ( $this->is_setup_intent_success_creation_redirection() ) {
					wc_add_notice( __( 'Payment method successfully added.', 'woocommerce-payments' ) );
					$user = wp_get_current_user();
					$this->token_service->clear_cached_payment_methods_for_user( $user->ID );
			}
			return;
		}

		if ( ! is_order_received_page() ) {
			return;
		}

		$payment_method = isset( $_GET['wc_payment_method'] ) ? wc_clean( wp_unslash( $_GET['wc_payment_method'] ) ) : '';
		if ( self::GATEWAY_ID !== $payment_method ) {
			return;
		}

		// The redirect return is always a top-level GET. Other requests to this page (e.g. the
		// block "Create Account" form, which POSTs back with its own nonce) must not be treated
		// as returns, or the nonce check below would fatal them via wp_nonce_ays(). See WOOPMNT-6279.
		if ( 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
			return;
		}

		$order_id = absint( get_query_var( 'order-received' ) );

		// Verify softly so a stale/refreshed return URL no-ops instead of fatalling.
		$is_nonce_valid = wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), $this->get_process_redirect_nonce_action( $order_id ) );
		if ( ! $is_nonce_valid ) {
			return;
		}

		if ( ! empty( $_GET['payment_intent_client_secret'] ) ) {
			$intent_id_from_request = isset( $_GET['payment_intent'] ) ? wc_clean( wp_unslash( $_GET['payment_intent'] ) ) : '';
		} elseif ( ! empty( $_GET['setup_intent_client_secret'] ) ) {
			$intent_id_from_request = isset( $_GET['setup_intent'] ) ? wc_clean( wp_unslash( $_GET['setup_intent'] ) ) : '';
		} else {
			return;
		}

		$order_key_from_request = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';
		$save_payment_method    = isset( $_GET['save_payment_method'] ) ? 'yes' === wc_clean( wp_unslash( $_GET['save_payment_method'] ) ) : false;

		if ( empty( $intent_id_from_request ) || empty( $order_id ) || empty( $order_key_from_request ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! is_a( $order, 'WC_Order' ) ) {
			// the ID of non-existing order was passed in.
			return;
		}

		if ( $order->get_order_key() !== $order_key_from_request ) {
			// Valid return url should have matching order key.
			return;
		}

		// The intent named in the request must be the one attached to the order by process_payment_for_order().
		// Zero-amount orders are no exception: their setup intent is attached the same way, and without this
		// check any succeeded setup intent on the account (e.g. a card saved under My Account) would complete them.
		if ( ! $this->is_proper_intent_used_with_order( $order, $intent_id_from_request ) ) {
			return;
		}

		$this->process_redirect_payment( $order, $intent_id_from_request, $save_payment_method );
	}

	/**
	 * Processes redirect payments.
	 *
	 * @param WC_Order $order The order being processed.
	 * @param string   $intent_id The Stripe setup/payment intent ID for the order payment.
	 * @param bool     $save_payment_method Boolean representing whether payment method for order should be saved.
	 *
	 * @throws Process_Payment_Exception When the payment intent has an error.
	 */
	public function process_redirect_payment( $order, $intent_id, $save_payment_method ) {
		try {
			$order_id = $order->get_id();
			if ( $order->has_status(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
					Order_Status::ON_HOLD,
				]
			) ) {
				return;
			}

			Logger::log( "Begin processing UPE redirect payment for order {$order_id} for the amount of {$order->get_total()}" );

			// Get user/customer for order.
			list( $user, $_unused_customer_id ) = $this->manage_customer_details_for_order( $order );

			$payment_needed = 0 < $order->get_total();

			// Get payment intent to confirm status.
			if ( $payment_needed ) {
				$request = Get_Intention::create( $intent_id );
				$request->set_hook_args( $order );
				/** @var WC_Payments_API_Payment_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent                 = $request->send();
				$client_secret          = $intent->get_client_secret();
				$status                 = $intent->get_status();
				$charge                 = $intent->get_charge();
				$charge_id              = $charge ? $charge->get_id() : null;
				$payment_method_id      = $intent->get_payment_method_id();
				$payment_method_details = $charge ? $charge->get_payment_method_details() : [];
				$payment_method_type    = $this->get_payment_method_type_from_payment_details( $payment_method_details );
				$error                  = $intent->get_last_payment_error();

				$intent_metadata = is_array( $intent->get_metadata() ) ? $intent->get_metadata() : [];
				$this->validate_order_id_received_vs_intent_meta_order_id( $order, $intent_metadata );
			} else {
				$request = Get_Setup_Intention::create( $intent_id );
				/** @var WC_Payments_API_Setup_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent = $request->send();

				// Setup intents created by process_payment_for_order() carry the order id in their metadata too.
				$this->validate_order_id_received_vs_intent_meta_order_id( $order, $intent->get_metadata() );

				$client_secret     = $intent->get_client_secret();
				$status            = $intent->get_status();
				$charge_id         = '';
				$charge            = null;
				$payment_method_id = $intent->get_payment_method_id();
				// SetupIntents carry no charge, so source the card details from the confirmed payment method
				// to brand the order title (and card meta) instead of falling back to a generic "Card". WOOPMNT-2882.
				$payment_method_details = $this->get_confirmed_payment_method_details( $payment_method_id );
				$payment_method_type    = $payment_method_details ? $payment_method_details['type'] : $intent->get_payment_method_type();
				$error                  = $intent->get_last_setup_error();
			}

			// Cancelling an order cancels a payment still open, but the shopper can approve it at the provider
			// and come back. The order already notes the cancel, and the shopper must not see it as received.
			// A payment cancelled some other way still cancels its order below.
			if ( Intent_Status::CANCELED === $status && $order->has_status( Order_Status::CANCELLED ) ) {
				throw new Process_Payment_Exception(
					__( 'This order was cancelled before its payment was completed, so you have not been charged.', 'woocommerce-payments' ),
					self::PROCESS_REDIRECT_CANCELLED_INTENT_ERROR_CODE
				);
			}

			if ( ! empty( $error ) ) {
				Logger::log( 'Error when processing payment: ' . ( $error['message'] ?? $error['code'] ?? '' ) );
				$error_code = $this->is_retryable_decline( $error )
					? self::PROCESS_REDIRECT_RETRYABLE_DECLINE_ERROR_CODE
					: 'upe_payment_intent_error';
				throw new Process_Payment_Exception(
					__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
					$error_code
				);
			} else {
				$payment_method = $this->get_selected_payment_method( $payment_method_type );
				if ( ! $payment_method ) {
					return;
				}

				if ( $save_payment_method && $payment_method->is_reusable() ) {
					try {
						$token = $payment_method->get_payment_token_for_user( $user, $payment_method_id );
						$this->add_token_to_order( $order, $token );
					} catch ( Exception $e ) {
						// If saving the token fails, log the error message but catch the error to avoid crashing the checkout flow.
						Logger::log( 'Error when saving payment method: ' . $e->getMessage() );
					}
				}

				$this->order_service->attach_intent_info_to_order( $order, $intent );
				$this->intent_charge = $charge;
				$this->attach_exchange_info_to_order( $order, $charge_id );
				if ( Intent_Status::SUCCEEDED === $status ) {
					$this->duplicate_payment_prevention_service->remove_session_processing_order( $order->get_id() );
				}
				$this->set_payment_method_title_for_order( $order, $payment_method_type, $payment_method_details );
				$this->store_card_details_meta_for_order( $order, $payment_method_type, $payment_method_details );
				$this->order_service->update_order_status_from_intent( $order, $intent );
				$this->order_service->attach_transaction_fee_to_order( $order, $charge );

				if ( Intent_Status::REQUIRES_ACTION === $status ) {
					// I don't think this case should be possible, but just in case...
					$next_action = $intent->get_next_action();
					if ( isset( $next_action['type'] ) && 'redirect_to_url' === $next_action['type'] && ! empty( $next_action['redirect_to_url']['url'] ) ) {
						wp_safe_redirect( $next_action['redirect_to_url']['url'] );
						exit;
					} else {
						$redirect_url = sprintf(
							'#wcpay-confirm-%s:%s:%s:%s',
							$payment_needed ? 'pi' : 'si',
							$order_id,
							$client_secret,
							wp_create_nonce( $this->get_update_order_status_nonce_action( $order_id ) )
						);
						wp_safe_redirect( $redirect_url );
						exit;
					}
				}
			}
		} catch ( Exception $e ) {
			Logger::exception( 'Error occurred during the redirect payment process.', $e );

			$is_order_id_mismatched_exception =
				$e instanceof Process_Payment_Exception
				&& self::PROCESS_REDIRECT_ORDER_MISMATCH_ERROR_CODE === $e->get_error_code();

			$is_retryable_decline =
				$e instanceof Process_Payment_Exception
				&& self::PROCESS_REDIRECT_RETRYABLE_DECLINE_ERROR_CODE === $e->get_error_code();

			$is_cancelled_intent =
				$e instanceof Process_Payment_Exception
				&& self::PROCESS_REDIRECT_CANCELLED_INTENT_ERROR_CODE === $e->get_error_code();

			if ( $is_retryable_decline && ! empty( $error ) ) {
				// The payment provider declined the payment, but the customer can retry with a
				// different payment method, so the order is left pending and the provider's error
				// details are recorded for the merchant.
				$message = $this->order_service->get_provider_decline_message( $error );
				$note    = $this->order_service->get_payment_failure_note( $order, $intent_id, $charge_id ?? '', $message );
				// The webhook may have already recorded the same failure, so don't duplicate the note.
				if ( ! $this->order_service->order_note_exists( $order, $note ) ) {
					$order->add_order_note( $note );
				}
			}

			// If the order ID mismatched exception is thrown, do not mark the order as failed.
			// Because the outcome of the payment intent is for another order, not for the order processed here.
			// Retryable declines also leave the order pending so the customer can try a different payment method.
			// The cancelled order of a cancelled payment stays as it is.
			if ( ! $is_order_id_mismatched_exception && ! $is_retryable_decline && ! $is_cancelled_intent ) {
				// Confirm our needed variables are set before using them due to there could be a server issue during the get_intent process.
				$status    = $status ?? null;
				$charge_id = $charge_id ?? null;

				if ( ! empty( $error ) ) {
					// Record the provider's decline details, matching the note the webhook adds for BNPL methods,
					// so a failure reported by both flows results in a single note.
					$this->order_service->mark_payment_declined( $order, $intent_id, $status, $charge_id, $error );
				} else {
					/* translators: localized exception message */
					$message = sprintf( __( 'UPE payment failed: %s', 'woocommerce-payments' ), $e->getMessage() );
					$this->order_service->mark_payment_failed( $order, $intent_id, $status, $charge_id, $message );
				}
			}

			wc_add_notice( WC_Payments_Utils::get_filtered_error_message( $e ), 'error' );

			if ( $is_retryable_decline ) {
				// Send the customer to the pay-for-order page so they can retry with a different payment method.
				$redirect_url = $order->get_checkout_payment_url();
			} else {
				$redirect_url = wc_get_checkout_url();
				if ( $is_order_id_mismatched_exception ) {
					$redirect_url = add_query_arg( self::PROCESS_REDIRECT_ORDER_MISMATCH_ERROR_CODE, 'yes', $redirect_url );
				}
			}
			$this->redirect_and_exit( $redirect_url );
		}
	}

	/**
	 * Redirects to the given URL and exits.
	 *
	 * @param string $url The URL to redirect to.
	 */
	protected function redirect_and_exit( string $url ): void {
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Whether a redirect payment error is a retryable decline, i.e. the payment provider
	 * declined the payment but the customer can pay with a different payment method.
	 *
	 * @param array $error The last payment/setup error of the intent.
	 *
	 * @return bool
	 */
	protected function is_retryable_decline( array $error ): bool {
		$code         = $error['code'] ?? '';
		$decline_code = $error['decline_code'] ?? '';

		return isset( self::RETRYABLE_DECLINE_CODES[ $code ] )
			&& in_array( $decline_code, self::RETRYABLE_DECLINE_CODES[ $code ], true );
	}

	/**
	 * Mandate must be shown and acknowledged by customer before deferred intent UPE payment can be processed.
	 * This applies to SEPA and Link payment methods.
	 * https://stripe.com/docs/payments/finalize-payments-on-the-server
	 *
	 * @return boolean True if mandate must be shown and acknowledged by customer before deferred intent UPE payment can be processed, false otherwise.
	 */
	public function is_mandate_data_required() {
		$is_stripe_link_enabled = Payment_Method::CARD === $this->get_selected_stripe_payment_type_id() && in_array( Payment_Method::LINK, $this->get_upe_enabled_payment_method_ids(), true );
		$is_sepa_debit_payment  = Payment_Method::SEPA === $this->get_selected_stripe_payment_type_id();

		return $is_stripe_link_enabled || $is_sepa_debit_payment;
	}

	/**
	 * Get the payment method of the gateway processing the request, which is what the intent is created for.
	 * When the request posts no payment method (subscription renewals, the card setup intent request), this is card.
	 * Payment method is only one in case of the deferred intent creation flow, hence the first element of the array is returned.
	 *
	 * @return string|null Payment method to use for the intent.
	 */
	public function get_payment_method_to_use_for_intent() {
		return $this->get_payment_methods_from_gateway_id( $this->has_posted_payment_method() ? $this->id : '' )[0];
	}

	/**
	 * Get the payment method posted with the request.
	 *
	 * The gateway processing the payment is the one WooCommerce validated, so the readers only check whether a
	 * payment method is posted and then use this gateway's own payment method. With nothing posted
	 * (subscription renewals, the card setup intent request) they keep their earlier fallbacks.
	 *
	 * @return string The posted payment method, or an empty string when none is posted.
	 */
	private function get_posted_payment_method(): string {
		return sanitize_text_field( wp_unslash( $_POST['payment_method'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Whether the request posts a payment method.
	 *
	 * @return bool
	 */
	private function has_posted_payment_method(): bool {
		return '' !== $this->get_posted_payment_method();
	}

	/**
	 * Logs a posted payment method that does not belong to this gateway, which process_payment() then ignores.
	 *
	 * Called from process_payment() only: the subscription "new payment method" order note runs on the card gateway
	 * while another gateway is legitimately posted, and must not log.
	 */
	private function maybe_log_ignored_payment_method(): void {
		$posted_payment_method = $this->get_posted_payment_method();
		if ( '' === $posted_payment_method || $posted_payment_method === $this->id ) {
			return;
		}

		// Express checkout posts `card` to the card gateway, and the wallet gateways are card payments too.
		$card_aliases = [
			Payment_Method::CARD,
			self::GATEWAY_ID . '_' . Payment_Method::APPLE_PAY,
			self::GATEWAY_ID . '_' . Payment_Method::GOOGLE_PAY,
		];
		if ( self::GATEWAY_ID === $this->id && in_array( $posted_payment_method, $card_aliases, true ) ) {
			return;
		}

		Logger::warning(
			sprintf(
				'Ignoring the posted payment method %s, which does not belong to the %s gateway processing the request.',
				wp_json_encode( substr( $posted_payment_method, 0, 64 ) ),
				$this->id
			)
		);
	}

	/**
	 * Get payment method types to attach to intention request.
	 *
	 * Apart from validated express checkout types, the types follow the gateway this is called on, not the posted
	 * payment method, so callers must use the gateway processing the payment. To resolve a specific gateway ID on
	 * purpose, use get_payment_methods_from_gateway_id().
	 *
	 * @param Payment_Information $payment_information Payment information object for transaction.
	 * @return array List of payment methods.
	 */
	public function get_payment_method_types( $payment_information ): array {
		// For Express Checkout payments, validate the payment method types sent by the client
		// against the server-authoritative list of enabled express payment methods.
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( ! empty( $_POST['wcpay-express-payment-method-types'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_types = $_POST['wcpay-express-payment-method-types'];
			// Guard against the field being sent as an array (e.g. wcpay-express-payment-method-types[]=...)
			// which would cause sanitize_text_field/json_decode to emit warnings.
			if ( ! is_string( $raw_types ) ) {
				$raw_types = '';
			}
			$express_payment_method_types = json_decode( sanitize_text_field( wp_unslash( $raw_types ) ), true );
			// Normalize to a flat list of strings — guard against nested arrays/objects in the JSON payload.
			$express_payment_method_types = is_array( $express_payment_method_types )
				? array_values( array_filter( $express_payment_method_types, 'is_string' ) )
				: [];
			if ( ! empty( $express_payment_method_types ) ) {
				$allowed   = $this->get_allowed_express_payment_method_types();
				$validated = array_values( array_intersect( $express_payment_method_types, $allowed ) );

				$rejected = array_diff( $express_payment_method_types, $allowed );
				if ( ! empty( $rejected ) ) {
					// Cap the logged list to avoid log spam from unbounded client input.
					// Use wp_json_encode to safely escape special characters (e.g. newlines from JSON decode).
					$rejected_log = wp_json_encode( array_slice( array_values( $rejected ), 0, 5 ) );
					Logger::warning(
						sprintf(
							'Express checkout payment method types rejected during validation: %s.',
							$rejected_log
						)
					);
				}

				if ( ! empty( $validated ) ) {
					return $validated;
				}
			}
		}

		$token           = $payment_information->get_payment_token();
		$payment_methods = [];

		if ( $this->has_posted_payment_method() ) {
			// All checkout requests should contain $_POST context, so we check this first.
			$payment_methods = $this->get_payment_methods_from_gateway_id( $this->id );
		} elseif ( ! is_null( $token ) ) {
			// If $_POST is empty, this may be a subscription renewal, where saved payment token will be present instead.
			$order           = $payment_information->get_order();
			$order_id        = $order instanceof WC_Order ? $order->get_id() : null;
			$payment_methods = $this->get_payment_methods_from_gateway_id( $token->get_gateway_id(), $order_id );

			// For saved Link tokens (e.g., subscription renewals), ensure Link is included in payment method types
			// regardless of whether Link is currently enabled at checkout. The token was valid when saved
			// and should continue to work for renewals.
			if ( $token instanceof \WC_Payment_Token_WCPay_Link && ! in_array( Payment_Method::LINK, $payment_methods, true ) ) {
				$payment_methods[] = Payment_Method::LINK;
			}
		}

		return $payment_methods;
	}

	/**
	 * Get the payment methods used in the request.
	 *
	 * @param string $gateway_id ID of processing payment gateway.
	 * @param int    $order_id ID of related order, if applicable.
	 * @return array List of payment methods.
	 */
	public function get_payment_methods_from_gateway_id( $gateway_id, $order_id = null ) {
		$split_upe_gateway_prefix = self::GATEWAY_ID . '_';
		// If $gateway_id begins with `woocommerce_payments_` payment method is a split UPE LPM.
		// Otherwise, $gateway_id must be `woocommerce_payments`.
		if ( substr( $gateway_id, 0, strlen( $split_upe_gateway_prefix ) ) === $split_upe_gateway_prefix ) {
			$payment_method = str_replace( $split_upe_gateway_prefix, '', $gateway_id );

			// Apple Pay and Google Pay are wrappers around card payments for Stripe.
			$card_wrappers = [ Payment_Method::APPLE_PAY, Payment_Method::GOOGLE_PAY ];
			if ( in_array( $payment_method, $card_wrappers, true ) ) {
				return [ Payment_Method::CARD ];
			}

			return [ $payment_method ];
		}

		$eligible_payment_methods = WC_Payments::get_gateway()->get_payment_method_ids_enabled_at_checkout( $order_id, true );

		// If $gateway_id is `woocommerce_payments`, this must be the CC gateway.
		// We only need to return single `card` payment method, adding `link` since Link is also supported.
		$payment_methods = [ Payment_Method::CARD ];
		if ( in_array( Payment_Method::LINK, $eligible_payment_methods, true ) ) {
			$payment_methods[] = Payment_Method::LINK;
		}

		return $payment_methods;
	}

	/**
	 * Get values for Stripe mandate_data parameter
	 *
	 * @param WC_Order|null $order Order the mandate is being created for, when available.
	 *
	 * @return array mandate_data values to use in request.
	 */
	private function get_mandate_data( ?WC_Order $order = null ) {
		return [
			'customer_acceptance' => [
				'type'   => 'online',
				'online' => [
					'ip_address' => $this->get_mandate_ip_address( $order ),
					'user_agent' => 'WooCommerce Payments/' . WC_Payments::get_code_version() . '; ' . get_bloginfo( 'url' ),
				],
			],
		];
	}

	/**
	 * Resolves the customer IP address to record on the mandate.
	 *
	 * Prefers the order, which holds the IP captured while the customer was present, the
	 * moment they accepted the mandate terms. Falls back to live request state, which is
	 * empty when no HTTP request exists (CLI cron, WP-CLI) and Stripe then rejects the
	 * intent with "Invalid IP address".
	 *
	 * Only customer-present payments reach here: should_send_mandate_data() sends nothing
	 * for merchant-initiated ones.
	 *
	 * @param WC_Order|null $order Order the mandate is being created for, when available.
	 *
	 * @return string Customer IP address, or an empty string when neither source has one.
	 */
	private function get_mandate_ip_address( ?WC_Order $order = null ): string {
		$order_ip_address = $order ? $order->get_customer_ip_address() : '';

		if ( ! empty( $order_ip_address ) ) {
			return $order_ip_address;
		}

		return WC_Geolocation::get_ip_address();
	}

	/**
	 * Determines whether mandate data should be sent to Stripe for this payment.
	 *
	 * Three conditions, none of them method-specific:
	 *
	 * - The payment method needs a mandate at all (is_mandate_data_required()).
	 * - The payment is not merchant-initiated. Stripe authorises those through the MIT /
	 *   network transaction ID framework established at the original checkout, so SCA
	 *   exemptions and dispute liability derive from that authentication rather than from
	 *   repeating acceptance per renewal (confirmed with Stripe, WOOPMNT-6299).
	 * - A valid customer IP is available. Stripe rejects a malformed ip_address outright but
	 *   accepts a confirmation carrying no mandate data, so omitting beats sending a payload
	 *   certain to fail. rest_is_ip_address() is a format check that allows private and
	 *   loopback addresses on purpose, since Stripe accepts them and loopback cron needs it.
	 *
	 * SEPA needs no carve-out: it is not reusable, so every SEPA subscription renews manually
	 * with the customer present and always reaches the last condition.
	 *
	 * @param Payment_Information $payment_information Payment information for the transaction.
	 *
	 * @return bool True when mandate data should be sent.
	 */
	private function should_send_mandate_data( Payment_Information $payment_information ): bool {
		if ( ! $this->is_mandate_data_required() ) {
			return false;
		}

		if ( $payment_information->is_merchant_initiated() ) {
			return false;
		}

		$order = $payment_information->get_order();

		if ( rest_is_ip_address( $this->get_mandate_ip_address( $order ) ) ) {
			return true;
		}

		Logger::warning(
			sprintf(
				'Skipping mandate data for order %s: no valid customer IP address is available.',
				$order ? $order->get_id() : 'unknown'
			)
		);

		return false;
	}

	/**
	 * Set formatted readable payment method title for order,
	 * using payment method details from accompanying charge.
	 *
	 * @param \WC_Order  $order WC Order being processed.
	 * @param string     $payment_method_type Stripe payment method key.
	 * @param array|bool $payment_method_details Array of payment method details from charge or false.
	 */
	public function set_payment_method_title_for_order( $order, $payment_method_type, $payment_method_details ) {
		$this->set_payment_method_title( $order, $payment_method_type, $payment_method_details, true );
	}

	/**
	 * Sets the order's gateway and payment method title; see set_payment_method_title_for_order().
	 *
	 * @param \WC_Order  $order                  WC Order being processed.
	 * @param string     $payment_method_type    Stripe payment method key.
	 * @param array|bool $payment_method_details Payment method details, or false.
	 * @param bool       $store_express_type     Whether to store the wallet as the order's express checkout
	 *                                           type. False while no charge confirms the wallet, since the stored
	 *                                           type outranks the wallet of every later payment of the order.
	 */
	private function set_payment_method_title( $order, $payment_method_type, $payment_method_details, bool $store_express_type ) {
		// Stripe returns type='card' for Link payments because Link wraps a stored card.
		if ( self::is_link_card_wallet( $payment_method_type, $payment_method_details ) ) {
			$payment_method_type = Payment_Method::LINK;
		}

		$payment_method = $this->get_selected_payment_method( $payment_method_type );
		if ( ! $payment_method ) {
			return;
		}

		// Detect express checkout type: first from metadata that may have been set earlier in the flow,
		// then fall back to Stripe's wallet info (authoritative for Apple Pay, Google Pay, Link).
		$express_checkout_type = $order->get_meta( '_wcpay_express_checkout_payment_method' );
		$wallet_type           = is_array( $payment_method_details ) ? $payment_method_details['card']['wallet']['type'] ?? null : null;
		// Amazon Pay reports its type at the top level rather than under card.wallet.
		if ( ! $wallet_type && is_array( $payment_method_details )
			&& 'amazon_pay' === ( $payment_method_details['type'] ?? null ) ) {
			$wallet_type = 'amazon_pay';
		}
		if ( ! $express_checkout_type && $wallet_type ) {
			$express_checkout_type = sanitize_text_field( $wallet_type );
			if ( $store_express_type ) {
				$order->update_meta_data( '_wcpay_express_checkout_payment_method', $express_checkout_type );
			}
		}

		// express checkout can be Amazon Pay/Google Pay/Apple Pay/Link,
		// but Google Pay/Apple Pay/Link use the `card` gateway; Amazon Pay has its own gateway.
		$effective_type = $express_checkout_type ? $express_checkout_type : $payment_method_type;

		$payment_methods_using_card = [ Payment_Method::CARD, Payment_Method::LINK, Payment_Method::GOOGLE_PAY, Payment_Method::APPLE_PAY ];
		$payment_gateway            = in_array( $effective_type, $payment_methods_using_card, true )
			? self::GATEWAY_ID
			: self::GATEWAY_ID . '_' . $effective_type;

		// this will ensure that the refunds are handled by the correct split gateway class.
		$order->set_payment_method( $payment_gateway );

		// Link is never an Express Checkout Element button; a `card.wallet.type = link` charge comes from the card
		// form, so it keeps the regular, account-country-aware title (e.g. "Onelink" for GB). The express meta
		// above is still stored, as the order-received page uses it to render the logo. WOOPMNT-6538.
		if ( $express_checkout_type && Payment_Method::LINK !== $express_checkout_type ) {
			$express_method = WC_Payments::get_payment_method_by_id( $express_checkout_type );
			$title          = $express_method ? $express_method->get_title() : 'Payment Request';
			/**
			 * Filters the suffix appended to the express checkout payment method title.
			 *
			 * @since 3.8.0
			 *
			 * @param string $suffix The payment method title suffix.
			 */
			$suffix = apply_filters( 'wcpay_payment_request_payment_method_title_suffix', 'WooPayments' );
			if ( ! empty( $suffix ) ) {
				$suffix = " ($suffix)";
			}
			$order->set_payment_method_title( $title . $suffix );
		} else {
			$order->set_payment_method_title( $payment_method->get_title( $this->get_account_country(), $payment_method_details ) );
		}

		$order->save();

		$this->sync_payment_method_to_subscriptions( $order );
	}

	/**
	 * Prepares Stripe metadata for a given order. The metadata later injected into intents, and
	 * used in transactions listing/details. If merchant connects an account to new store, listing/details
	 * keeps working even if orders are not available anymore - the metadata provides needed details.
	 *
	 * @param WC_Order     $order        Order being processed.
	 * @param Payment_Type $payment_type Enum stating whether payment is single or recurring.
	 *
	 * @return array Array of keyed metadata values.
	 */
	protected function get_metadata_from_order( $order, $payment_type ) {
		$service = wcpay_get_container()->get( OrderService::class );
		return $service->get_payment_metadata( $order->get_id(), $payment_type );
	}

	/**
	 * Given the charge data, checks if there was an exchange and adds it to the given order as metadata
	 *
	 * The Stripe exchange rate feeds the Multi-Currency reporting layer only (Analytics order-stats revenue
	 * figures and the rate copied onto refund rows) — never the charge, refund, payout, or tax amounts. When
	 * it is absent, Analytics falls back to the order-time _wcpay_multi_currency_order_exchange_rate, so a
	 * fetch failure must not block checkout: it is swallowed and logged, at the cost of slightly less precise
	 * reported revenue. This runs on the payment-completion path; see WOOPMNT-6209.
	 *
	 * @param WC_Order $order The order to update.
	 * @param string   $charge_id ID of the charge to attach data from.
	 */
	public function attach_exchange_info_to_order( $order, $charge_id ) {
		// Taken and cleared up front, so that whichever way this returns, a long-running process (CLI, cron) does
		// not keep the charge on the gateway, and a later call cannot read it.
		$intent_charge       = $this->intent_charge;
		$this->intent_charge = null;

		if ( empty( $charge_id ) ) {
			return;
		}

		$currency_store   = strtolower( get_option( 'woocommerce_currency' ) );
		$currency_order   = strtolower( $order->get_currency() );
		$currency_account = strtolower( $this->account->get_account_default_currency() );

		// If the default currency for the store is different from the currency for the merchant's Stripe account,
		// the conversion rate provided by Stripe won't make sense, so we should not attach it to the order meta data
		// and instead we'll rely on the _wcpay_multi_currency_order_exchange_rate meta key for analytics.
		if ( $currency_store !== $currency_account ) {
			return;
		}

		if ( $currency_order !== $currency_account ) {
			try {
				// We check that the currency used in the order is different than the one set in the WC Payments account
				// to avoid requesting the charge if not needed. The intent response usually carries the charge's
				// balance transaction already, so the charge is fetched only when it has no exchange rate to give.
				// A callback on wcpay_get_charge_request can replace that request, so with one attached the charge
				// is always fetched and the callback keeps running.
				$exchange_rate = has_filter( 'wcpay_get_charge_request' ) ? null : $this->get_exchange_rate_from_intent_charge( $intent_charge, $charge_id );
				if ( null === $exchange_rate ) {
					$request = Get_Charge::create( $charge_id );
					$request->set_hook_args( $charge_id );
					$charge = $request->send();

					$exchange_rate = $charge['balance_transaction']['exchange_rate'] ?? null;
				}
				if ( isset( $exchange_rate ) ) {
					$exchange_rate = WC_Payments_Utils::interpret_string_exchange_rate( $exchange_rate, $currency_order, $currency_account );
					$order->update_meta_data( '_wcpay_multi_currency_stripe_exchange_rate', $exchange_rate );
					$order->save_meta_data();
				}
			} catch ( Exception $e ) {
				// Log the error and don't block checkout — the exchange-rate meta is analytics-only.
				Logger::log( 'Error attaching the Stripe exchange rate to the order ' . $order->get_id() . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Reads the exchange rate from the balance transaction of the intent charge.
	 *
	 * @param WC_Payments_API_Charge|null $intent_charge The charge of the intent being handled, if any.
	 * @param string                      $charge_id     ID of the charge the exchange rate is needed for.
	 *
	 * @return mixed The exchange rate, or null when the intent charge is another one or carries no usable rate.
	 */
	private function get_exchange_rate_from_intent_charge( $intent_charge, $charge_id ) {
		if ( null === $intent_charge || $intent_charge->get_id() !== $charge_id ) {
			return null;
		}

		// An unexpanded balance transaction is only its ID, so the charge is fetched for the rate.
		$balance_transaction = $intent_charge->get_balance_transaction();
		if ( ! is_array( $balance_transaction ) ) {
			return null;
		}

		$exchange_rate = $balance_transaction['exchange_rate'] ?? null;

		// A missing, blank or zero rate falls back to fetching the charge.
		return is_numeric( $exchange_rate ) && $exchange_rate > 0 ? $exchange_rate : null;
	}

	/**
	 * Saves the payment token to the order.
	 *
	 * @param WC_Order         $order The order.
	 * @param WC_Payment_Token $token The token to save.
	 */
	public function add_token_to_order( $order, $token ) {
		$payment_token = $this->get_payment_token( $order );

		// This could lead to tokens being saved twice in an order's payment tokens, but it is needed so that shoppers
		// may re-use a previous card for the same subscription, as we consider the last token to be the active one.
		// We can't remove the previous entry for the token because WC_Order does not support removal of tokens [1] and
		// we can't delete the token as it might be used somewhere else.
		// [1] https://github.com/woocommerce/woocommerce/issues/11857.
		if ( is_null( $payment_token ) || $token->get_id() !== $payment_token->get_id() ) {
			$order->add_payment_token( $token );
		}

		$this->maybe_add_token_to_subscription_order( $order, $token );
	}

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
	public function ensure_payment_method_token_for_order( $order, $payment_method_id, $user = null ) {
		$token = $this->get_payment_token( $order );
		if ( $token instanceof WC_Payment_Token && $payment_method_id === $token->get_token() ) {
			$this->add_token_to_order( $order, $token );
			return $token;
		}

		$user = $this->get_payment_token_user_for_order( $order, $user );
		if ( ! $user instanceof WP_User || empty( $user->ID ) ) {
			throw new Exception( __( 'Unable to save payment method for subscription. The order customer could not be found.', 'woocommerce-payments' ) );
		}

		$gateway_ids      = [ self::GATEWAY_ID ];
		$order_gateway_id = $order->get_payment_method();
		if ( is_string( $order_gateway_id ) && 0 === strpos( $order_gateway_id, self::GATEWAY_ID ) ) {
			$gateway_ids[] = $order_gateway_id;
		}

		foreach ( array_unique( $gateway_ids ) as $gateway_id ) {
			$tokens = WC_Payment_Tokens::get_customer_tokens( $user->ID, $gateway_id );
			foreach ( $tokens as $customer_token ) {
				if ( $customer_token instanceof WC_Payment_Token && $payment_method_id === $customer_token->get_token() ) {
					$this->add_token_to_order( $order, $customer_token );
					return $customer_token;
				}
			}
		}

		$token = $this->token_service->add_payment_method_to_user( $payment_method_id, $user );
		$this->add_token_to_order( $order, $token );

		return $token;
	}

	/**
	 * Retrieve payment token from a subscription or order.
	 *
	 * @param WC_Order $order Order or subscription object.
	 *
	 * @return null|WC_Payment_Token Last token associated with order or subscription.
	 */
	protected function get_payment_token( $order ) {
		$order_tokens = $order->get_payment_tokens();
		$token_id     = end( $order_tokens );
		return ! $token_id ? null : WC_Payment_Tokens::get( $token_id );
	}

	/**
	 * Can the order be refunded?
	 *
	 * @param  WC_Order $order Order object.
	 * @return bool
	 */
	public function can_refund_order( $order ) {
		return $order && $this->order_service->get_charge_id_for_order( $order );
	}

	/**
	 * Refund a charge.
	 *
	 * @param  int    $order_id - the Order ID to process the refund for.
	 * @param  float  $amount   - the amount to refund.
	 * @param  string $reason   - the reason for refunding.
	 *
	 * @return bool|WP_Error - Whether the refund went through. Returns a WP_Error if an Exception occurs during execution.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return false;
		}

		// If this order is not captured yet, don't try and refund it. Instead, return an appropriate error message.
		if ( Intent_Status::REQUIRES_CAPTURE === $this->order_service->get_intention_status_for_order( $order ) ) {
			return new WP_Error(
				'uncaptured-payment',
				__( "This payment hasn't been captured, so there's nothing to refund. To release the hold, choose 'Cancel authorization' under 'Order actions'. If that option is missing, check the payment details under Payments > Transactions.", 'woocommerce-payments' )
			);
		}

		// Refund without an amount is a no-op, but required to succeed in
		// case merchant needs it to re-stock order items.
		if ( '0.00' === sprintf( '%0.2f', $amount ?? 0 ) ) {
			return true;
		}

		// If the entered amount is not valid stop without making a request.
		if ( $amount < 0 || $amount > $order->get_total() ) {
			return new WP_Error(
				'invalid-amount',
				__( 'The refund amount is not valid.', 'woocommerce-payments' )
			);
		}

		$charge_id = $this->order_service->get_charge_id_for_order( $order );
		$currency  = $this->order_service->get_wcpay_intent_currency_for_order( $order );

		try {
			// If the payment method is Interac, the refund already exists (refunded via Mobile app).
			$is_refunded_off_session = Payment_Method::INTERAC_PRESENT === $this->get_payment_method_type_for_order( $order );
			if ( $is_refunded_off_session ) {
				$refund_amount              = WC_Payments_Utils::prepare_amount( $amount ?? $order->get_total(), $order->get_currency() );
				$list_charge_refund_request = List_Charge_Refunds::create();
				$list_charge_refund_request->set_charge( $charge_id );

				$list_charge_refund_response = $list_charge_refund_request->send();

				$refunds = array_filter(
					$list_charge_refund_response['data'] ?? [],
					static function ( $refund ) use ( $refund_amount ) {
							return 'succeeded' === $refund['status'] && $refund_amount === $refund['amount'];
					}
				);

				if ( [] === $refunds ) {

					return new WP_Error(
						'wcpay_edit_order_refund_not_possible',
						__( 'You shall refund this payment in the same application where the payment was made.', 'woocommerce-payments' )
					);
				}

				$refund = array_pop( $refunds );
			} else {
				$refund_request = Refund_Charge::create();
				$refund_request->set_charge( $charge_id );
				if ( null !== $amount ) {
					$refund_request->set_amount( WC_Payments_Utils::prepare_amount( $amount, $order->get_currency() ) );
				}
				$refund_request->set_full_reason( $reason );
				$refund = $refund_request->send();
			}
			$currency = strtoupper( $refund['currency'] );
			Tracker::track_admin( 'wcpay_edit_order_refund_success' );
		} catch ( Exception $e ) {
			// Default reason so the failure tracking below always has a value, even on branches that don't build a richer note.
			$note = $e->getMessage();
			if ( $e instanceof API_Exception && 'insufficient_balance_for_refund' === $e->get_error_code() ) {
				// Handle insufficient_balance_for_refund error.
				$this->order_service->handle_insufficient_balance_for_refund( $order, WC_Payments_Utils::prepare_amount( $amount, $order->get_currency() ) );
			} else {
				$note = sprintf(
					/* translators: %1: the successfully charged amount, %2: error message */
					__( 'A refund of %1$s failed to complete: %2$s', 'woocommerce-payments' ),
					WC_Payments_Explicit_Price_Formatter::get_explicit_price( wc_price( $amount, [ 'currency' => $currency ] ), $order ),
					$e->getMessage()
				);

				Logger::log( $note );
				$order->add_order_note( $note );
			}

			$this->order_service->set_wcpay_refund_status_for_order( $order, 'failed' );
			Tracker::track_admin( 'wcpay_edit_order_refund_failure', [ 'reason' => $note ] );
			return new WP_Error( 'wcpay_edit_order_refund_failure', $e->getMessage() );
		}

		$wc_refund = WC_Payments_Utils::get_last_refund_from_order_id( $order->get_id() );
		if ( ! $wc_refund ) {
			// translators: %1$: order id.
			return new WP_Error( 'wcpay_edit_order_refund_not_found', sprintf( __( 'A refund cannot be found for order: %1$s', 'woocommerce-payments' ), $order->get_id() ) );
		}
		// There is no error. Refund status can be either pending or succeeded, add a note to the order and update the refund status.
		$this->order_service->add_note_and_metadata_for_created_refund( $order, $wc_refund, $refund['id'], $refund['balance_transaction'] ?? null, Refund_Status::PENDING === $refund['status'] );

		return true;
	}

	/**
	 * Checks whether a refund through the gateway has already failed.
	 *
	 * @param WC_Order $order The order to check.
	 * @return boolean
	 */
	public function has_refund_failed( $order ) {
		return Refund_Status::FAILED === $this->order_service->get_wcpay_refund_status_for_order( $order );
	}

	/**
	 * Gets the payment method type used for an order, if any
	 *
	 * @param WC_Order $order The order to get the payment method type for.
	 *
	 * @return string
	 */
	private function get_payment_method_type_for_order( $order ): string {
		// An online card payment needs no remote lookup: its details are stored with the ID of the charge they came
		// from, so details left by an earlier attempt are not taken for the current payment. In-person charges are
		// typed card_present or interac_present, never card; the channel check is a second guard that sends every order
		// taken in person through the lookup.
		$stored_details = $this->order_service->get_payment_method_details_for_current_charge( $order );
		if ( Payment_Method::CARD === ( $stored_details['type'] ?? null )
			&& '' === $order->get_meta( WC_Payments_Order_Service::IPP_CHANNEL_META_KEY ) ) {
			return Payment_Method::CARD;
		}

		$payment_method_details = [];
		if ( $this->order_service->get_payment_method_id_for_order( $order ) ) {
			$payment_method_id      = $this->order_service->get_payment_method_id_for_order( $order );
			$payment_method_details = $this->payments_api_client->get_payment_method( $payment_method_id );
		} elseif ( $this->order_service->get_intent_id_for_order( $order ) ) {
			$payment_intent_id = $this->order_service->get_intent_id_for_order( $order );

			$request = Get_Intention::create( $payment_intent_id );
			$request->set_hook_args( $order );

			$payment_intent = $request->send();

			$charge                 = $payment_intent ? $payment_intent->get_charge() : null;
			$payment_method_details = $charge ? $charge->get_payment_method_details() : [];
		}

		return $payment_method_details['type'] ?? 'unknown';
	}

	/**
	 * Get option from DB or connected account.
	 *
	 * Overrides parent method to retrieve some options from connected account.
	 *
	 * @param  string $key           Option key.
	 * @param  mixed  $empty_value   Value when empty.
	 * @return string|array|int|bool The value specified for the option or a default value for the option.
	 */
	public function get_option( $key, $empty_value = null ) {
		switch ( $key ) {
			case 'enabled':
				return parent::get_option( static::METHOD_ENABLED_KEY, $empty_value );
			case 'account_country':
				return $this->get_account_country();
			case 'account_statement_descriptor':
				return $this->get_account_statement_descriptor();
			case 'account_statement_descriptor_kanji':
				return $this->get_account_statement_descriptor_kanji();
			case 'account_statement_descriptor_kana':
				return $this->get_account_statement_descriptor_kana();
			case 'account_business_name':
				return $this->get_account_business_name();
			case 'account_business_url':
				return $this->get_account_business_url();
			case 'account_business_support_address':
				return $this->get_account_business_support_address();
			case 'account_business_support_email':
				return $this->get_account_business_support_email();
			case 'account_business_support_phone':
				return $this->get_account_business_support_phone();
			case 'account_branding_logo':
				return $this->get_account_branding_logo();
			case 'account_branding_icon':
				return $this->get_account_branding_icon();
			case 'account_branding_primary_color':
				return $this->get_account_branding_primary_color();
			case 'account_branding_secondary_color':
				return $this->get_account_branding_secondary_color();
			case 'account_domestic_currency':
				return $this->get_account_domestic_currency();
			case 'account_communications_email':
				return $this->get_account_communications_email();
			case 'deposit_schedule_interval':
				return $this->get_deposit_schedule_interval();
			case 'deposit_schedule_weekly_anchor':
				return $this->get_deposit_schedule_weekly_anchor();
			case 'deposit_schedule_monthly_anchor':
				return $this->get_deposit_schedule_monthly_anchor();
			case 'deposit_delay_days':
				return $this->get_deposit_delay_days();
			case 'deposit_status':
				return $this->get_deposit_status();
			case 'deposit_restrictions':
				return $this->get_deposit_restrictions();
			case 'deposit_completed_waiting_period':
				return $this->get_deposit_completed_waiting_period();
			case 'current_protection_level':
				return $this->get_current_protection_level();
			case 'advanced_fraud_protection_settings':
				return $this->get_advanced_fraud_protection_settings();

			default:
				return parent::get_option( $key, $empty_value );
		}
	}

	/**
	 * Return the name of the option in the WP DB.
	 * Overrides parent method so the option key is the same as the parent class.
	 */
	public function get_option_key() {
		return $this->plugin_id . $this->id . '_settings';
	}


	/**
	 * Update a single option.
	 * Overrides parent method to use different key for `enabled`.
	 *
	 * @param string $key Option key.
	 * @param mixed  $value Value to set.
	 * @return bool was anything saved?
	 */
	public function update_option( $key, $value = '' ) {
		if ( 'enabled' === $key ) {
			$key = static::METHOD_ENABLED_KEY;
		}
		return parent::update_option( $key, $value );
	}

	/**
	 * Updates whether woopay is enabled or disabled.
	 *
	 * @param bool $is_woopay_enabled Whether woopay should be enabled.
	 */
	public function update_is_woopay_enabled( $is_woopay_enabled ) {
		$current_is_woopay_enabled = 'yes' === $this->get_option( 'platform_checkout', 'no' );

		if ( $is_woopay_enabled !== $current_is_woopay_enabled ) {
			WC_Payments::woopay_tracker()->maybe_record_admin_event(
				$is_woopay_enabled ? 'woopay_enabled' : 'woopay_disabled',
				[ 'test_mode' => WC_Payments::mode()->is_test() ? 1 : 0 ]
			);

			$this->update_option( 'platform_checkout', $is_woopay_enabled ? 'yes' : 'no' );

			if ( ! $is_woopay_enabled ) {
				$this->update_option( 'platform_checkout_last_disable_date', gmdate( 'Y-m-d' ) );
			}

			if ( ! $is_woopay_enabled ) {
				WooPay_Order_Status_Sync::remove_webhook();

				// Turning WooPay off supersedes any platform default stored during onboarding, so drop it:
				// otherwise a later visit to the connection success page re-enables WooPay. Only a real
				// change counts, because settings saves post this value even when it is unchanged.
				delete_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT );
			}
		}
	}

	/**
	 * Updates whether woopay global theme support is enabled or disabled.
	 *
	 * @param bool $value Whether woopay global theme support should be enabled.
	 */
	public function update_is_woopay_global_theme_support_enabled( $value ) {
		$current_value = 'yes' === $this->get_option( 'is_woopay_global_theme_support_enabled', 'no' );

		if ( $value !== $current_value ) {
			WC_Payments::woopay_tracker()->maybe_record_admin_event(
				$value ? 'woopay_global_theme_support_enabled' : 'woopay_global_theme_support_disabled',
				[ 'test_mode' => WC_Payments::mode()->is_test() ? 1 : 0 ]
			);

			$this->update_option( 'is_woopay_global_theme_support_enabled', $value ? 'yes' : 'no' );
		}
	}


	/**
	 * Checks whether the WooPay global theme support is enabled.
	 *
	 * @return bool The result.
	 */
	public function is_woopay_global_theme_support_enabled() {
		return WC_Payments_Features::is_woopay_global_theme_support_eligible() && 'yes' === $this->get_option( 'is_woopay_global_theme_support_enabled' );
	}

	/**
	 * Init settings for gateways.
	 */
	public function init_settings() {
		parent::init_settings();

		// Get the basic enabled value from settings.
		$is_enabled = ! empty( $this->settings[ static::METHOD_ENABLED_KEY ] ) && 'yes' === $this->settings[ static::METHOD_ENABLED_KEY ];

		// Card and express checkout methods are not in the UPE enabled list,
		// so they only need the basic enabled setting check. Without this
		// early return, they would fall through to the UPE list verification
		// below and always end up disabled.
		if ( 'card' === $this->stripe_id || $this->payment_method->is_express_checkout() ) {
			return;
		}

		// For split gateways, also verify the method is in the UPE enabled list.
		// This prevents sync issues where a gateway has enabled=yes but isn't
		// actually configured for checkout in the UPE settings.
		if ( $is_enabled ) {
			$upe_enabled_methods = $this->get_upe_enabled_payment_method_ids();
			$this->enabled       = in_array( $this->stripe_id, $upe_enabled_methods, true ) ? 'yes' : 'no';
		} else {
			$this->enabled = 'no';
		}
	}

	/**
	 * Get payment capture type from WCPay settings.
	 *
	 * @return Payment_Capture_Type MANUAL or AUTOMATIC depending on the settings.
	 */
	protected function get_capture_type() {
		return $this->is_manual_capture_enabled() ? Payment_Capture_Type::MANUAL() : Payment_Capture_Type::AUTOMATIC();
	}

	/**
	 * Checks whether payments are authorized at checkout and captured later.
	 *
	 * The setting applies to the whole store, but only the card gateway saves it. Every other
	 * payment method's gateway has its own settings row, so they all read it from the card gateway.
	 *
	 * @return bool
	 */
	private function is_manual_capture_enabled(): bool {
		return 'yes' === WC_Payments::get_gateway()->get_option( 'manual_capture' );
	}

	/**
	 * Map fields that need to be updated and update the fields server side.
	 *
	 * @param array $settings Plugin settings.
	 *
	 * @return array|WP_Error Updated fields.
	 */
	public function update_account_settings( array $settings ) {
		$account_settings = [];
		foreach ( static::ACCOUNT_SETTINGS_MAPPING as $name => $account_key ) {
			if ( isset( $settings[ $name ] ) ) {
				$account_settings[ $account_key ] = $settings[ $name ];
			}
		}

		$result = $this->update_account( $account_settings );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $account_settings;
	}

	/**
	 * Gets connected account statement descriptor.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch account descriptor.
	 *
	 * @return string Statement descriptor of default value.
	 */
	public function get_account_statement_descriptor( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_statement_descriptor();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account statement descriptor.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account statement descriptor.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch account descriptor.
	 *
	 * @return string Statement descriptor of default value.
	 */
	public function get_account_statement_descriptor_kanji( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_statement_descriptor_kanji();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account statement descriptor.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account statement descriptor.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch account descriptor.
	 *
	 * @return string Statement descriptor of default value.
	 */
	public function get_account_statement_descriptor_kana( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_statement_descriptor_kana();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account statement descriptor.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account business name.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch business name.
	 *
	 * @return string Business name or default value.
	 */
	protected function get_account_business_name( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_business_name();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account business name.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account business url.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch business url.
	 *
	 * @return string Business url or default value.
	 */
	protected function get_account_business_url( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_business_url();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account business URL.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account business address.
	 *
	 * @param array $default_value Value to return when not connected or failed to fetch business address.
	 *
	 * @return array Business address or default value.
	 */
	protected function get_account_business_support_address( $default_value = [] ): array {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_business_support_address();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account business support address.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account business support email.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch business support email.
	 *
	 * @return string Business support email or default value.
	 */
	protected function get_account_business_support_email( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_business_support_email();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get business support email.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account business support phone.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch business support phone.
	 *
	 * @return string Business support phone or default value.
	 */
	protected function get_account_business_support_phone( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_business_support_phone();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account business support phone.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account branding logo.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch branding logo.
	 *
	 * @return string Business support branding logo or default value.
	 */
	protected function get_account_branding_logo( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_branding_logo();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account branding logo.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account branding icon.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch branding icon.
	 *
	 * @return string Business support branding icon or default value.
	 */
	protected function get_account_branding_icon( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_branding_icon();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account\'s branding icon.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account branding primary color.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch branding primary color.
	 *
	 * @return string Business support branding primary color or default value.
	 */
	protected function get_account_branding_primary_color( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_branding_primary_color();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account\'s branding primary color.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account branding secondary color.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch branding secondary color.
	 *
	 * @return string Business support branding secondary color or default value.
	 */
	protected function get_account_branding_secondary_color( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_branding_secondary_color();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account\'s branding secondary color.' . $e );
		}

		return $default_value;
	}

	/**
	 * Gets connected account communications email.
	 *
	 * @param string $default_value Value to return when not connected or failed to fetch communications email.
	 *
	 * @return string Communications email or default value.
	 */
	protected function get_account_communications_email( $default_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_communications_email();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account\'s communication email.' . $e );
		}

		return $default_value;
	}

	/**
	 * Retrieves the domestic currency of the current account based on its country.
	 * It will fallback to the store's currency if the account's country is not supported.
	 *
	 * @return string The domestic currency code.
	 */
	public function get_account_domestic_currency(): string {
		$merchant_country    = strtoupper( $this->account->get_account_country() );
		$country_locale_data = $this->localization_service->get_country_locale_data( $merchant_country );

		// Check for missing country locale data.
		if ( ! isset( $country_locale_data['currency_code'] ) ) {
			Logger::error(
				sprintf(
					'Could not find locale data for merchant country: %s. Falling back to the merchant\'s default currency.',
					$merchant_country
				)
			);
			return $this->account->get_account_default_currency();
		}

		return $country_locale_data['currency_code'];
	}

	/**
	 * Gets connected account deposit schedule interval.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch deposit schedule.
	 *
	 * @return string Interval or default value.
	 */
	protected function get_deposit_schedule_interval( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_schedule_interval();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit schedule interval.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account deposit schedule weekly anchor.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch deposit schedule weekly anchor.
	 *
	 * @return string Weekly anchor or default value.
	 */
	protected function get_deposit_schedule_weekly_anchor( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_schedule_weekly_anchor();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit schedule weekly anchor.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account deposit schedule monthly anchor.
	 *
	 * @param int|null $empty_value Empty value to return when not connected or fails to fetch deposit schedule monthly anchor.
	 *
	 * @return int|null Monthly anchor or default value.
	 */
	protected function get_deposit_schedule_monthly_anchor( $empty_value = null ) {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_schedule_monthly_anchor();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit schedule monthly anchor.' . $e );
		}
		return null === $empty_value ? null : (int) $empty_value;
	}

	/**
	 * Gets connected account deposit delay days.
	 *
	 * @param int $default_value Value to return when not connected or fails to fetch deposit delay days. Default is 7 days.
	 *
	 * @return int number of days.
	 */
	protected function get_deposit_delay_days( int $default_value = 7 ): int {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_delay_days() ?? $default_value;
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit delay days.' . $e );
		}
		return $default_value;
	}

	/**
	 * Gets connected account country.
	 *
	 * @param string $default_value Value to return when not connected or fails to fetch account details. Default is US.
	 *
	 * @return string code of the country.
	 */
	public function get_account_country( string $default_value = Country_Code::UNITED_STATES ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_account_country() ?? $default_value;
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get account country.' . $e );
		}
		return $default_value;
	}

	/**
	 * Gets connected account deposit status.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch deposit status.
	 *
	 * @return string deposit status or default value.
	 */
	protected function get_deposit_status( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_status();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit status.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets connected account deposit restrictions.
	 *
	 * @param string $empty_value Empty value to return when not connected or fails to fetch deposit restrictions.
	 *
	 * @return string deposit restrictions or default value.
	 */
	protected function get_deposit_restrictions( string $empty_value = '' ): string {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_restrictions();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get deposit restrictions.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets the completed deposit waiting period value.
	 *
	 * @param bool $empty_value Empty value to return when not connected or fails to fetch the completed deposit waiting period value.
	 *
	 * @return bool The completed deposit waiting period value or default value.
	 */
	protected function get_deposit_completed_waiting_period( bool $empty_value = false ): bool {
		try {
			if ( $this->is_connected() ) {
				return $this->account->get_deposit_completed_waiting_period();
			}
		} catch ( Exception $e ) {
			Logger::error( 'Failed to get the deposit waiting period value.' . $e );
		}
		return $empty_value;
	}

	/**
	 * Gets the current fraud protection level value.
	 *
	 * @return  string The current fraud protection level.
	 */
	protected function get_current_protection_level() {
		$this->maybe_refresh_fraud_protection_settings();
		return get_option( 'current_protection_level', 'basic' );
	}

	/**
	 * Gets the advanced fraud protection level settings value.
	 *
	 * @return  array|string The advanced level fraud settings for the store, if not saved, the default ones.
	 *                       If there's a fetch error, it returns "error".
	 */
	protected function get_advanced_fraud_protection_settings() {
		// Check if Stripe is connected.
		if ( ! $this->is_connected() ) {
			return [];
		}

		$this->maybe_refresh_fraud_protection_settings();
		$transient_value = get_transient( 'wcpay_fraud_protection_settings' );
		return false === $transient_value ? 'error' : $transient_value;
	}

	/**
	 * Checks if a fraud protection rule is enabled.
	 *
	 * @param string $rule The rule to check.
	 *
	 * @return bool True if the rule is enabled, false otherwise.
	 */
	protected function is_fraud_rule_enabled( string $rule ): bool {
		$settings = $this->get_advanced_fraud_protection_settings();

		if ( ! is_array( $settings ) ) {
			return false;
		}

		foreach ( $settings as $setting ) {
			if ( $rule === $setting['key'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if the transaction was blocked by AVS verification fraud rule.
	 *
	 * @param string|null $error_code The error code to check.
	 * @param string|null $error_type The error type to check.
	 *
	 * @return bool True if the transaction was blocked by the AVS verification fraud rule, false otherwise.
	 */
	private function is_blocked_by_avs_verification_fraud_rule( ?string $error_code, ?string $error_type ): bool {
		$is_avs_verification_rule_enabled = $this->is_fraud_rule_enabled( 'avs_verification' );
		$is_incorrect_zip_error           = 'card_error' === $error_type && 'incorrect_zip' === $error_code;

		return $is_avs_verification_rule_enabled && $is_incorrect_zip_error;
	}

	/**
	 * Checks if the transaction was blocked by fraud rules.
	 *
	 * @param Exception $e The exception to check.
	 *
	 * @return bool True if the transaction was blocked by fraud rules, false otherwise.
	 */
	protected function is_blocked_by_fraud_rules( Exception $e ): bool {
		if ( ! ( $e instanceof API_Exception ) ) {
			return false;
		}

		$error_code = $e->get_error_code() ?? null;
		$error_type = $e->get_error_type();

		$blocked_by_fraud_rule = 'wcpay_blocked_by_fraud_rule' === $error_code;

		// Since the AVS mismatch is part of the advanced fraud prevention, we need to consider that as a blocked order.
		$blocked_by_avs_mismatch = $this->is_blocked_by_avs_verification_fraud_rule( $error_code, $error_type );

		return $blocked_by_fraud_rule || $blocked_by_avs_mismatch;
	}

	/**
	 * Checks the synchronicity of fraud protection settings with the server, and updates the local cache when needed.
	 *
	 * @return  void
	 */
	protected function maybe_refresh_fraud_protection_settings() {
		// It'll be good to run this only once per call, because if it succeeds, the latter won't require
		// to run again, and if it fails, it will fail on other calls too.
		static $runonce = false;

		// If already ran this before on this call, return.
		if ( $runonce ) {
			return;
		}

		// Check if we have local cache available before pulling it from the server.
		// If the transient exists, do nothing.
		$cached_server_settings = get_transient( 'wcpay_fraud_protection_settings' );

		if ( false === $cached_server_settings ) {
			// When both local and server values don't exist, we need to reset the protection level on both to "Basic".
			$needs_reset = false;

			try {
				// There's no cached ruleset, or the cache has expired. Try to fetch it from the server.
				$latest_server_ruleset = $this->payments_api_client->get_latest_fraud_ruleset();
				if ( isset( $latest_server_ruleset['ruleset_config'] ) ) {
					// Update the local cache from the server.
					set_transient( 'wcpay_fraud_protection_settings', $latest_server_ruleset['ruleset_config'], DAY_IN_SECONDS );
					// Get the matching level for the ruleset, and set the option.
					update_option( 'current_protection_level', Fraud_Risk_Tools::get_matching_protection_level( $latest_server_ruleset['ruleset_config'] ) );
					return;
				}
				// If the response doesn't contain a ruleset, probably there's an error. Grey out the form.
			} catch ( API_Exception $ex ) {
				if ( 'wcpay_fraud_ruleset_not_found' === $ex->get_error_code() ) {
					// If fetching returned a 'wcpay_fraud_ruleset_not_found' exception, save the basic protection as the server ruleset,
					// and update the client with the same config.
					$needs_reset = true;
				}
				// If the exception isn't what we want, probably there's an error. Grey out the form.
			}

			if ( $needs_reset ) {
				// Set the Basic protection level as the default on both client and server.
				$basic_protection_settings = Fraud_Risk_Tools::get_basic_protection_settings();
				$this->payments_api_client->save_fraud_ruleset( $basic_protection_settings );
				set_transient( 'wcpay_fraud_protection_settings', $basic_protection_settings, DAY_IN_SECONDS );
				update_option( 'current_protection_level', 'basic' );
			}

			// Set the static flag to prevent duplicate calls to this method.
			$runonce = true;
		}
	}

	/**
	 * Updates the fraud rules depending on some settings when those settings have changed.
	 *
	 * @return  void           This is a readonly action.
	 */
	public function update_fraud_rules_based_on_general_options() {
		// If the protection level is not "advanced", no need to run this, because it won't contain the IP country filter.
		if ( 'advanced' !== $this->get_current_protection_level() ) {
			return;
		}

		// If the ruleset can't be parsed, skip updating.
		$ruleset = $this->get_advanced_fraud_protection_settings();
		if (
			'error' === $ruleset
			|| ! is_array( $ruleset )
			|| ! Fraud_Risk_Tools::is_valid_ruleset_array( $ruleset )
		) {
			return;
		}

		$needs_update = false;
		foreach ( $ruleset as &$rule_array ) {
			if ( isset( $rule_array['key'] ) && Fraud_Risk_Tools::RULE_INTERNATIONAL_IP_ADDRESS === $rule_array['key'] ) {
				$new_rule_array = Fraud_Risk_Tools::get_international_ip_address_rule()->to_array();
				if ( isset( $rule_array['check'] )
					&& isset( $new_rule_array['check'] )
					&& wp_json_encode( $rule_array['check'] ) !== wp_json_encode( $new_rule_array['check'] )
				) {
					$rule_array   = $new_rule_array;
					$needs_update = true;
				}
			}
		}

		// Update the possibly changed values on the server, and the transient.
		if ( $needs_update ) {
			$this->payments_api_client->save_fraud_ruleset( $ruleset );
			set_transient( 'wcpay_fraud_protection_settings', $ruleset, DAY_IN_SECONDS );
		}
	}

	/**
	 * The URL for the current payment method's icon.
	 *
	 * @return string The payment method icon URL.
	 */
	public function get_icon_url() {
		return $this->payment_method->get_icon();
	}

	/**
	 * Handles connected account update when plugin settings saved.
	 *
	 * Adds error message to display in admin notices in case of failure.
	 *
	 * @param array $account_settings Stripe account settings.
	 * Supported: statement_descriptor, business_name, business_url, business_support_address,
	 * business_support_email, business_support_phone, branding_logo, branding_icon,
	 * branding_primary_color, branding_secondary_color.
	 *
	 * $return array | WP_Error Update account result.
	 *
	 * @throws Exception
	 */
	public function update_account( $account_settings ) {
		if ( empty( $account_settings ) ) {
			return;
		}

		$stripe_account_update_response = $this->account->update_stripe_account( $account_settings );

		if ( is_wp_error( $stripe_account_update_response ) ) {
			$msg = __( 'Failed to update Stripe account. ', 'woocommerce-payments' ) . $stripe_account_update_response->get_error_message();
			$this->add_error( $msg );
		}

		return $stripe_account_update_response;
	}

	/**
	 * Validates statement descriptor value
	 *
	 * @param  string $key Field key.
	 * @param  string $value Posted Value.
	 *
	 * @return string                   Sanitized statement descriptor.
	 * @throws InvalidArgumentException When statement descriptor is invalid.
	 */
	public function validate_account_statement_descriptor_field( $key, $value ) {
		// Since the value is escaped, and we are saving in a place that does not require escaping, apply stripslashes.
		$value = trim( stripslashes( $value ) );

		// Validation can be done with a single regex but splitting into multiple for better readability.
		$valid_length   = '/^.{5,22}$/';
		$has_one_letter = '/^.*[a-zA-Z]+/';
		$no_specials    = '/^[^*"\'<>]*$/';

		if (
			! preg_match( $valid_length, $value ) ||
			! preg_match( $has_one_letter, $value ) ||
			! preg_match( $no_specials, $value )
		) {
			throw new InvalidArgumentException( __( 'Customer bank statement is invalid. Statement should be between 5 and 22 characters long, contain at least single Latin character and does not contain special characters: \' " * &lt; &gt;', 'woocommerce-payments' ) );
		}

		return $value;
	}

	/**
	 * Add capture and cancel actions for orders with an authorized charge.
	 *
	 * @param array $actions - Actions to make available in order actions metabox.
	 */
	public function add_order_actions( $actions ) {
		global $theorder;

		if ( ! is_object( $theorder ) ) {
			return $actions;
		}

		if ( strpos( $theorder->get_payment_method(), self::GATEWAY_ID ) !== 0 ) {
			return $actions;
		}

		if ( Intent_Status::REQUIRES_CAPTURE !== $this->order_service->get_intention_status_for_order( $theorder ) ) {
			return $actions;
		}

		// if order is already completed, we shouldn't capture the charge anymore.
		if ( in_array( $theorder->get_status(), wc_get_is_paid_statuses(), true ) ) {
			return $actions;
		}

		$new_actions = [
			'capture_charge'       => __( 'Capture charge', 'woocommerce-payments' ),
			'cancel_authorization' => __( 'Cancel authorization', 'woocommerce-payments' ),
		];

		return array_merge( $new_actions, $actions );
	}

	/**
	 * Capture previously authorized charge.
	 *
	 * Captures the intent in the order's transaction ID. A caller that checked another intent must compare it first.
	 *
	 * @param WC_Order $order - Order to capture charge on.
	 * @param bool     $include_level3 - Whether to include level 3 data in payment intent.
	 * @param array    $intent_metadata - Intent metadata retrieved earlier in the calling method.
	 *
	 * @return array An array containing the status (succeeded/failed), id (intent ID), message (error message if any), and http code
	 */
	public function capture_charge( $order, $include_level3 = true, $intent_metadata = [] ) {
		$intent_id                = null;
		$amount                   = $order->get_total();
		$is_authorization_expired = false;
		$intent                   = null;
		$status                   = null;
		$error_message            = null;
		$error_code               = null;

		try {
			$intent_id           = $order->get_transaction_id();
			$payment_type        = $this->is_payment_recurring( $order->get_id() ) ? Payment_Type::RECURRING() : Payment_Type::SINGLE();
			$metadata_from_order = $this->get_metadata_from_order( $order, $payment_type );
			$merged_metadata     = array_merge( (array) $metadata_from_order, (array) $intent_metadata ); // prioritize metadata from mobile app.

			$capture_intention_request = Capture_Intention::create( $intent_id );
			$capture_intention_request->set_amount_to_capture( WC_Payments_Utils::prepare_amount( $amount, $order->get_currency() ) );
			$capture_intention_request->set_metadata( $merged_metadata );
			$capture_intention_request->set_hook_args( $order );
			if ( $include_level3 && $this->order_service->should_send_level3_data_for_capture( $order ) ) {
				$capture_intention_request->set_level3( $this->get_level3_data_from_order( $order ) );
			}
			$intent = $capture_intention_request->send();

			$status    = $intent->get_status();
			$http_code = 200;
		} catch ( API_Exception $e ) {
			try {
				$error_message = $e->getMessage();
				$http_code     = $e->get_http_code();
				$error_code    = $e->get_error_code();
				$extra_details = [];

				if ( $e instanceof Amount_Too_Small_Exception ) {
					$extra_details          = [
						'minimum_amount'          => $e->get_minimum_amount(),
						'minimum_amount_currency' => strtoupper( $e->get_currency() ),
					];
					$minimum_amount_details = sprintf(
						/* translators: %s: formatted minimum amount with currency */
						__( 'The minimum amount to capture is %s.', 'woocommerce-payments' ),
						WC_Payments_Utils::format_explicit_currency(
							WC_Payments_Utils::interpret_stripe_amount( $e->get_minimum_amount(), $e->get_currency() ),
							$e->get_currency()
						)
					);
					$error_message = $error_message . ' ' . $minimum_amount_details;
				}

				$request = Get_Intention::create( $intent_id );
				$request->set_hook_args( $order );
				// Fetch the Intent to check if it's already expired and the site missed the "charge.expired" webhook,
				// or if the payment was captured although the capture request failed.
				$intent = $request->send();

				if ( Intent_Status::CANCELED === $intent->get_status() ) {
					$is_authorization_expired = true;
				} elseif ( Intent_Status::SUCCEEDED === $intent->get_status() ) {
					$status        = Intent_Status::SUCCEEDED;
					$http_code     = 200;
					$error_message = null;
					$error_code    = null;
					$extra_details = [];
				}
			} catch ( API_Exception $ge ) {
				// Ignore any errors during the intent retrieval, and add the failed capture note below with the
				// original error message.
				$error_message = $e->getMessage();
				$http_code     = $e->get_http_code();
				$error_code    = $e->get_error_code();
			}
		}

		Tracker::track_admin( 'wcpay_merchant_captured_auth' );

		// There is a possibility of the intent being null, so we need to get the charge_id safely.
		$charge    = ! empty( $intent ) ? $intent->get_charge() : null;
		$charge_id = ! empty( $charge ) ? $charge->get_id() : $this->order_service->get_charge_id_for_order( $order );

		$this->intent_charge = $charge;
		$this->attach_exchange_info_to_order( $order, $charge_id );

		if ( Intent_Status::SUCCEEDED === $status ) {
			$this->order_service->process_captured_payment( $order, $intent );
		} elseif ( $is_authorization_expired ) {
			$this->order_service->mark_payment_capture_expired( $order, $intent_id, Intent_Status::CANCELED, $charge_id );
		} else {
			if ( ! empty( $error_message ) ) {
				$error_message = esc_html( $error_message );
			} else {
				$http_code = 502;
			}

			$this->order_service->mark_payment_capture_failed( $order, $intent_id, Intent_Status::REQUIRES_CAPTURE, $charge_id, $error_message );
		}

		return [
			'status'        => $status ?? 'failed',
			'id'            => ! empty( $intent ) ? $intent->get_id() : null,
			'message'       => $error_message,
			'http_code'     => $http_code,
			'error_code'    => $error_code,
			'extra_details' => $extra_details ?? [],
		];
	}

	/**
	 * Cancel previously authorized charge.
	 *
	 * Voids the intent in the order's transaction ID. A caller that checked another intent must compare it first.
	 *
	 * @param WC_Order $order - Order to cancel authorization on.
	 */
	public function cancel_authorization( $order ) {
		$intent        = null;
		$status        = null;
		$error_message = null;
		$http_code     = null;

		try {
			$request = Cancel_Intention::create( $order->get_transaction_id() );
			$request->set_hook_args( $order );
			$intent    = $request->send();
			$status    = $intent->get_status();
			$http_code = 200;
		} catch ( API_Exception $e ) {
			try {
				// Fetch the Intent to check if it's already expired and the site missed the "charge.expired" webhook.
				$request = Get_Intention::create( $order->get_transaction_id() );
				$request->set_hook_args( $order );
				$intent = $request->send();

				$status = $intent->get_status();
				if ( Intent_Status::CANCELED !== $status ) {
					$error_message = $e->getMessage();
				}
			} catch ( API_Exception $ge ) {
				// Ignore any errors during the intent retrieval, and add the failed cancellation note below with the
				// original error message.
				$error_message = $e->getMessage();
				$http_code     = $e->get_http_code();
			}
		}

		if ( Intent_Status::CANCELED === $status ) {
			$this->order_service->update_order_status_from_intent( $order, $intent );
		} else {
			if ( ! empty( $error_message ) ) {
				$note = sprintf(
					WC_Payments_Utils::esc_interpolated_html(
						/* translators: %1: error message  */
						__(
							'Canceling authorization <strong>failed</strong> to complete with the following message: <code>%1$s</code>.',
							'woocommerce-payments'
						),
						[
							'strong' => '<strong>',
							'code'   => '<code>',
						]
					),
					esc_html( $error_message )
				);
				$order->add_order_note( $note );
			} else {
				$order->add_order_note(
					WC_Payments_Utils::esc_interpolated_html(
						__( 'Canceling authorization <strong>failed</strong> to complete.', 'woocommerce-payments' ),
						[ 'strong' => '<strong>' ]
					)
				);
			}

			$this->order_service->set_intention_status_for_order( $order, $status );
			$order->save();
			$http_code = 502;
		}

		return [
			'status'    => $status ?? 'failed',
			'id'        => ! empty( $intent ) ? $intent->get_id() : null,
			'message'   => $error_message,
			'http_code' => $http_code,
		];
	}

	/**
	 * Create the level 3 data array to send to Stripe when making a purchase.
	 *
	 * @param WC_Order $order The order that is being paid for.
	 * @return array          The level 3 data to send to Stripe.
	 */
	public function get_level3_data_from_order( WC_Order $order ): array {
		return wcpay_get_container()->get( Level3Service::class )->get_data_from_order( $order->get_id() );
	}

	/**
	 * Builds the order-scoped nonce action for the update_order_status AJAX handler.
	 *
	 * Folding the order id into the action stops a nonce a shopper gets for their
	 * own order from being replayed against someone else's. See WOOPMNT-6380.
	 *
	 * @param int $order_id The order the nonce authorizes.
	 * @return string The nonce action.
	 */
	private function get_update_order_status_nonce_action( int $order_id ): string {
		return 'wcpay_update_order_status_nonce_' . $order_id;
	}

	/**
	 * Builds the nonce action for the UPE redirect return.
	 *
	 * @param int $order_id The order ID.
	 * @return string The nonce action.
	 */
	private function get_process_redirect_nonce_action( int $order_id ): string {
		return 'wcpay_process_redirect_order_nonce_' . $order_id;
	}

	/**
	 * Rejects an intent created for a different order.
	 *
	 * An order can end up storing another order's intent (e.g. copied by Subscriptions),
	 * so the intent's own metadata decides which order it pays. See WOOPMNT-5356.
	 *
	 * @param WC_Payments_API_Abstract_Intention $intent The intent fetched for the order.
	 * @param WC_Order                           $order  The order being updated.
	 *
	 * @throws Intent_Authentication_Exception When the intent was created for another order.
	 */
	private function ensure_intent_belongs_to_order( $intent, WC_Order $order ): void {
		$metadata = $intent->get_metadata();

		$intent_order_id = is_numeric( $metadata['order_id'] ?? '' ) ? (int) $metadata['order_id'] : 0;
		if ( $order->get_id() === $intent_order_id ) {
			return;
		}

		// WooPay intents identify the store order by its number.
		$paid_on_woopay      = filter_var( $metadata['paid_on_woopay'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$intent_order_number = is_numeric( $metadata['order_number'] ?? '' ) ? (int) $metadata['order_number'] : 0;
		if ( $paid_on_woopay && $order->get_id() === $intent_order_number ) {
			return;
		}

		throw new Intent_Authentication_Exception(
			__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
			'intent_id_mismatch'
		);
	}

	/**
	 * Handle AJAX request after authenticating payment at checkout.
	 *
	 * This function is used to update the order status after the user has
	 * been asked to authenticate their payment.
	 *
	 * This function is used for both:
	 * - regular checkout
	 * - Pay for Order page
	 *
	 * @throws Exception - If nonce is invalid.
	 */
	public function update_order_status() {
		$intent_id_received = null;
		$order              = null;
		try {
			$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

			// The nonce is bound to the order id, so it is verified against the
			// requested order rather than accepted for any order. This prevents an
			// unauthenticated caller from acting on an order it does not own. See
			// WOOPMNT-6380.
			$is_nonce_valid = check_ajax_referer( $this->get_update_order_status_nonce_action( $order_id ), false, false );
			if ( ! $is_nonce_valid ) {
				throw new Process_Payment_Exception(
					__( "We're not able to process this payment. Please refresh the page and try again.", 'woocommerce-payments' ),
					'invalid_referrer'
				);
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				throw new Process_Payment_Exception(
					__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
					'order_not_found'
				);
			}

			$intent_id          = $this->order_service->get_intent_id_for_order( $order );
			$intent_id_received = isset( $_POST['intent_id'] )
			? sanitize_text_field( wp_unslash( $_POST['intent_id'] ) )
			/* translators: This will be used to indicate an unknown value for an ID. */
			: __( 'unknown', 'woocommerce-payments' );

			if ( empty( $intent_id ) ) {
				throw new Intent_Authentication_Exception(
					__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
					'empty_intent_id'
				);
			}

			// Check that the intent saved in the order matches the intent used as part of the
			// authentication process. The ID of the intent used is sent with
			// the AJAX request. We are about to use the status of the intent saved in
			// the order, so we need to make sure the intent that was used for authentication
			// is the same as the one we're using to update the status.
			if ( $intent_id !== $intent_id_received ) {
				throw new Intent_Authentication_Exception(
					__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
					'intent_id_mismatch'
				);
			}

			$amount                                = $order->get_total();
			$payment_method_details                = false;
			$is_changing_payment                   = isset( $_POST['is_changing_payment'] )
				? filter_var( wp_unslash( $_POST['is_changing_payment'] ), FILTER_VALIDATE_BOOLEAN )
				: null;
			$is_subscription_payment_method_change = $this->is_changing_payment_method_for_subscription_from_request( $is_changing_payment, $order );

			if ( $amount > 0 && ! $is_subscription_payment_method_change ) {
				// An exception is thrown if an intent can't be found for the given intent ID.
				$request = Get_Intention::create( $intent_id );
				$request->set_hook_args( $order );
				$intent = $request->send();
				$this->ensure_intent_belongs_to_order( $intent, $order );

				$status    = $intent->get_status();
				$charge    = $intent->get_charge();
				$charge_id = ! empty( $charge ) ? $charge->get_id() : null;

				// Capture the actual card details from the charge so the order's payment method title (and,
				// via sync, the subscription's) reflects the card used — brand and funding — instead of a
				// generic "Card". The 3DS/SCA pay-for-renewal flow lands here after frontend authentication;
				// the synchronous non-3DS path already does this in process_payment_for_order(). See WOOPMNT-2882.
				if ( ! empty( $charge ) ) {
					$payment_method_details = $charge->get_payment_method_details();
				}

				$this->intent_charge = $charge;
				$this->attach_exchange_info_to_order( $order, $charge_id );

				// A new payment for the order stops the order naming an attempt left waiting, then cancels it.
				// This request may have read the order just before that. What was fetched is about to be
				// written to the order, and a cancelled intent would cancel the order, so the order must still
				// name the intent now. That is read from the table, since no cache of this request knows what
				// another one wrote, right before the first of those writes: the exchange rate above can take a
				// request of its own.
				if ( $intent_id !== $this->order_service->get_stored_intent_id( $order ) ) {
					throw new Intent_Authentication_Exception(
						__( "We're not able to process this payment. Please try again later.", 'woocommerce-payments' ),
						'intent_id_mismatch'
					);
				}

				$this->order_service->attach_intent_info_to_order( $order, $intent );
				$this->order_service->attach_transaction_fee_to_order( $order, $charge );
			} else {
				// For $0 orders, fetch the Setup Intent instead.
				$setup_intent_request = Get_Setup_Intention::create( $intent_id );
				/** @var WC_Payments_API_Setup_Intention $intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
				$intent = $setup_intent_request->send();
				$this->ensure_intent_belongs_to_order( $intent, $order );
				$status = $intent->get_status();

				// For $0 orders (free trials), directly complete the order when SetupIntent succeeds.
				// This is similar to how WC Stripe Gateway handles it - calling payment_complete()
				// directly ensures the order transitions to the correct status and activates subscriptions.
				// Otherwise, the order would be in a "Pending payment" state and the subscription would be "Pending".
				if (
					Intent_Status::SUCCEEDED === $status
					&& ! $order->is_paid()
					&& ! $is_subscription_payment_method_change
					// Once completed, an order put back on hold, cancelled or failed stays that way when the callback runs again.
					&& ! $this->order_service->is_order_completed_by_intent( $order, $intent_id )
				) {
					// $0 orders (free trials) confirm a SetupIntent with no charge to read the card from.
					// Source the card details from the confirmed payment method so the order, its synced
					// subscription, and the completion email show the real card instead of a generic "Card".
					// Set the title BEFORE payment_complete(), which fires the customer email. Assign into the
					// method-scoped $payment_method_details (not a local) so the later ! empty( $token ) block
					// re-applies the SAME branded title rather than overwriting it back to a generic "Card" with
					// the still-false default — mirroring how the $amount > 0 branch feeds the charge details
					// into $payment_method_details. WOOPMNT-2882.
					$payment_method_details = $this->get_confirmed_payment_method_details( $intent->get_payment_method_id() );
					if ( $payment_method_details ) {
						$this->set_payment_method_title_for_order( $order, $payment_method_details['type'], $payment_method_details );
						$this->store_card_details_meta_for_order( $order, $payment_method_details['type'], $payment_method_details );
					}

					$this->order_service->set_completed_intent_id_for_order( $order, $intent_id );
					$order->payment_complete( $intent_id );

					$order->add_order_note( $this->order_service->generate_zero_amount_payment_success_note( $order, $intent_id ) );
					$this->order_service->set_intention_status_for_order( $order, $status );
					$order->save();
				}
			}

			$payment_method_id = $intent->get_payment_method_id();

			// For SetupIntents confirmed via frontend (e.g., ECE with confirmation tokens),
			// store the payment method ID in order meta. This ensures subscription renewals
			// can find the payment method even if token creation fails later.
			if ( ! empty( $payment_method_id ) ) {
				$this->order_service->set_payment_method_id_for_order( $order, $payment_method_id );
			}

			if ( Intent_Status::SUCCEEDED === $status ) {
				$this->duplicate_payment_prevention_service->remove_session_processing_order( $order->get_id() );
			}

			// A subscription card change has no save checkbox. Notify once when its SetupIntent first succeeds.
			$confirmed_subscription_change = $is_subscription_payment_method_change && Intent_Status::SUCCEEDED === $status
				&& function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order )
				&& Intent_Status::SUCCEEDED !== $this->order_service->get_intention_status_for_order( $order );

			// Determine whether the payment method should be saved for this order. Subscriptions and
			// subscription renewals must always save it so the subscription can be charged off-session
			// for future renewals. is_payment_recurring() treats both as recurring — it accounts for
			// renewals, which wcs_order_contains_subscription()'s default order types exclude. See WOOPMNT-2882.
			$is_recurring_payment       = $confirmed_subscription_change || $this->is_payment_recurring( $order->get_id() );
			$should_save_payment_method = $is_recurring_payment || ( isset( $_POST['should_save_payment_method'] ) && 'true' === $_POST['should_save_payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			// Save and attach the payment token BEFORE updating the order status. Updating the status
			// fires WCS' woocommerce_subscriptions_paid_for_failed_renewal_order hook, which runs
			// update_failing_payment_method() -> get_payment_token( $renewal_order ) to copy the token
			// onto the subscription. If the token were attached afterwards (as it was previously), the
			// subscription would keep the old failing card. Attaching it first also prevents
			// maybe_schedule_subscription_order_tracking() from overwriting _payment_method_id back to
			// the previously-stored card when the order status save fires. See WOOPMNT-2882.
			$token = null;
			if ( $intent->is_authorized() && $should_save_payment_method && ! empty( $payment_method_id ) ) {
				try {
					$token = $this->ensure_payment_method_token_for_order( $order, $payment_method_id, wp_get_current_user() );
				} catch ( Exception $e ) {
					Logger::log( 'Error when saving payment method: ' . $e->getMessage() );

					// For recurring payments (subscriptions and renewals), token creation failure is
					// critical - renewals will fail. Re-throw the exception so the customer sees an error
					// instead of a successful checkout that will fail on the first renewal.
					if ( $is_recurring_payment ) {
						throw new Exception(
							__( 'Unable to save payment method for subscription. Please try again or use a different payment method.', 'woocommerce-payments' )
						);
					}
				}
			}

			// Set the branded payment method title + card meta from the charge details BEFORE the status
			// update. update_order_status_from_intent() -> payment_complete() fires the customer order/renewal
			// email synchronously, and that email renders get_payment_method_title(); the title must already
			// reflect the real card or the email falls back to a generic "Card". Unauthorized intents are
			// skipped: after a decline, the charge details belong to the card that failed. See WOOPMNT-2882.
			if ( $intent->is_authorized() && ( ! empty( $token ) || $payment_method_details ) ) {
				$payment_method_type = ! empty( $token )
					? $this->get_payment_method_type_for_setup_intent( $intent, $token )
					: $this->get_payment_method_type_from_payment_details( $payment_method_details );
				$this->set_payment_method_title_for_order( $order, $payment_method_type, $payment_method_details );
				$this->store_card_details_meta_for_order( $order, $payment_method_type, $payment_method_details );
			}

			// A card change only saves the card: completing the subscription would pay its last unpaid renewal.
			if ( $is_subscription_payment_method_change ) {
				if ( $confirmed_subscription_change ) {
					$this->notify_subscription_payment_method_change( $order, $payment_method_id );
				}
				// The cancel/capture handlers read a non-terminal status as an open authorization.
				$this->order_service->set_intention_status_for_order( $order, $status );
			} else {
				$this->order_service->update_order_status_from_intent( $order, $intent );
			}

			if ( $intent->is_authorized() ) {
				// Stock reduction is left to WooCommerce core (see note in process_payment_for_order()).
				// Confirmation runs on the shopper's cookie session, even when the order used a separate product cart.
				$used_isolated_cart = isset( $_POST['wcpay_isolated_cart'] ) && '1' === $_POST['wcpay_isolated_cart'];
				if ( ! $is_subscription_payment_method_change && ! $used_isolated_cart ) {
					WC()->cart->empty_cart();
				}

				$return_url = $this->get_return_url( $order );

				if ( $is_subscription_payment_method_change ) {
					$this->maybe_update_subscription_payment_method( $order );
					$return_url = method_exists( $order, 'get_view_order_url' ) ? $order->get_view_order_url() : $this->get_return_url( $order );
				} elseif ( $used_isolated_cart ) {
					$return_url = ( new WC_Payments_Payment_Request_Session() )->store_api_order_received_return_url( $return_url );
				}

				// Send back redirect URL in the successful case.
				echo wp_json_encode(
					[
						'return_url' => $return_url,
					]
				);
				wp_die();
			}
		} catch ( Intent_Authentication_Exception $e ) {
			$error_code = $e->get_error_code();

			switch ( $error_code ) {
				case 'intent_id_mismatch':
				case 'empty_intent_id': // The empty_intent_id case needs the same handling.
					$note = sprintf(
						WC_Payments_Utils::esc_interpolated_html(
							/* translators: %1: transaction ID of the payment or a translated string indicating an unknown ID. */
							__( 'A payment with ID <code>%1$s</code> was used in an attempt to pay for this order. This payment intent ID does not match any payments for this order, so it was ignored and the order was not updated.', 'woocommerce-payments' ),
							[
								'code' => '<code>',
							]
						),
						$intent_id_received
					);
					$order->add_order_note( $note );
					break;
			}

			// Send back error so it can be displayed to the customer.
			echo wp_json_encode(
				[
					'error' => [
						'message' => $e->getMessage(),
					],
				]
			);
			wp_die();
		} catch ( Exception $e ) {
			// Send back error so it can be displayed to the customer.
			echo wp_json_encode(
				[
					'error' => [
						'message' => $e->getMessage(),
					],
				]
			);
			wp_die();
		}
	}

	/**
	 * Add payment method via account screen.
	 *
	 * @throws Add_Payment_Method_Exception If payment method is missing.
	 */
	public function add_payment_method() {
		try {

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! isset( $_POST['wcpay-setup-intent'] ) ) {
				throw new Add_Payment_Method_Exception(
					sprintf(
						/* translators: %s: WooPayments */
						__( 'A %s payment method was not provided', 'woocommerce-payments' ),
						'WooPayments'
					),
					'payment_method_intent_not_provided'
				);
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$setup_intent_id = ! empty( $_POST['wcpay-setup-intent'] ) ? wc_clean( $_POST['wcpay-setup-intent'] ) : false;

			$customer_id = $this->customer_service->get_customer_id_by_user_id( get_current_user_id() );

			if ( ! $setup_intent_id || null === $customer_id ) {
				throw new Add_Payment_Method_Exception(
					__( "We're not able to add this payment method. Please try again later", 'woocommerce-payments' ),
					'invalid_setup_intent_id'
				);
			}

			$setup_intent_request = Get_Setup_Intention::create( $setup_intent_id );
			/** @var WC_Payments_API_Setup_Intention $setup_intent */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
			$setup_intent = $setup_intent_request->send();

			if ( Intent_Status::SUCCEEDED !== $setup_intent->get_status() ) {
				throw new Add_Payment_Method_Exception(
					__( 'Failed to add the provided payment method. Please try again later', 'woocommerce-payments' ),
					'invalid_response_status'
				);
			}

			// The form posts the setup intent ID, so only accept an intent created for this user's customer.
			if ( $customer_id !== $setup_intent->get_customer_id() ) {
				throw new Add_Payment_Method_Exception(
					__( "We're not able to add this payment method. Please try again later", 'woocommerce-payments' ),
					'invalid_setup_intent_customer'
				);
			}

			$payment_method = $setup_intent->get_payment_method_id();
			$this->token_service->add_payment_method_to_user( $payment_method, wp_get_current_user() );

			/**
			 * Filters the URL to redirect to after a payment method is added.
			 *
			 * @since 2.3.0
			 *
			 * @param string $url The redirect URL.
			 */
			$redirect_url = apply_filters( 'wcpay_get_add_payment_method_redirect_url', wc_get_endpoint_url( 'payment-methods' ) );

			return [
				'result'   => 'success',
				'redirect' => $redirect_url,
			];
		} catch ( Exception $e ) {
			wc_add_notice( WC_Payments_Utils::get_filtered_error_message( $e ), 'error', [ 'icon' => 'error' ] );
			Logger::log( 'Error when adding payment method: ' . $e->getMessage() );
			return [
				'result' => 'error',
			];
		}
	}

	/**
	 * When an order is created/updated, we want to add an ActionScheduler job to send this data to
	 * the payment server.
	 *
	 * @param int           $order_id  The ID of the order that has been created.
	 * @param WC_Order|null $order     The order that has been created.
	 */
	public function schedule_order_tracking( $order_id, $order = null ) {
		// Prevent re-entrant scheduling when track_order() writes meta via save_meta_data(),
		// which fires woocommerce_update_order and would schedule a spurious update event.
		if ( doing_action( 'wcpay_track_new_order' ) || doing_action( 'wcpay_track_update_order' ) ) {
			return;
		}

		$this->maybe_schedule_subscription_order_tracking( $order_id, $order );

		// If Sift is not enabled, exit out and don't do the tracking here.
		if ( ! isset( $this->fraud_service->get_fraud_services_config()['sift'] ) ) {
			return;
		}

		// Sometimes the woocommerce_update_order hook might be called with just the order ID parameter,
		// so we need to fetch the order here.
		if ( is_null( $order ) ) {
			$order = wc_get_order( $order_id );
		}

		// We only want to track orders created by our payment gateway, and orders with a payment method set.
		if ( $order->get_payment_method() !== self::GATEWAY_ID || empty( $this->order_service->get_payment_method_id_for_order( $order ) ) ) {
			return;
		}

		// Check whether this is an order we haven't previously tracked a creation event for.
		if ( $order->get_meta( '_new_order_tracking_complete' ) !== 'yes' ) {
			// Schedule the action to send this information to the payment server.
			$this->action_scheduler_service->schedule_job(
				strtotime( '+5 seconds' ),
				'wcpay_track_new_order',
				[ 'order_id' => $order_id ]
			);
		} else {
			// Schedule an update action to send this information to the payment server.
			$this->action_scheduler_service->schedule_job(
				strtotime( '+5 seconds' ),
				'wcpay_track_update_order',
				[ 'order_id' => $order_id ]
			);
		}
	}

	/**
	 * Create a setup intent when adding cards using the my account page.
	 *
	 * @return WC_Payments_API_Setup_Intention
	 *
	 * @throws API_Exception
	 * @throws \WCPay\Core\Exceptions\Server\Request\Extend_Request_Exception
	 * @throws \WCPay\Core\Exceptions\Server\Request\Immutable_Parameter_Exception
	 * @throws \WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception
	 */
	public function create_and_confirm_setup_intent() {
		$payment_information             = Payment_Information::from_payment_request( $_POST, null, null, null, null, $this->get_payment_method_to_use_for_intent() ); // phpcs:ignore WordPress.Security.NonceVerification
		$should_save_in_platform_account = false;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST['save_payment_method_in_platform_account'] ) && filter_var( wp_unslash( $_POST['save_payment_method_in_platform_account'] ), FILTER_VALIDATE_BOOLEAN ) ) {
			$should_save_in_platform_account = true;
		}

		// Determine the customer adding the payment method, create one if we don't have one already.
		$user        = wp_get_current_user();
		$customer_id = $this->customer_service->get_customer_id_by_user_id( $user->ID );
		if ( null === $customer_id ) {
			$customer_data = WC_Payments_Customer_Service::map_customer_data( null, new WC_Customer( $user->ID ) );
			$customer_id   = $this->customer_service->create_customer_for_user( $user, $customer_data );
		}

		$request = Create_And_Confirm_Setup_Intention::create();
		$request->set_customer( $customer_id );
		$request->set_payment_method( $payment_information->get_payment_method() );
		$request->set_fingerprint( $payment_information->get_fingerprint() );
		$request->assign_hook( 'wcpay_create_and_confirm_setup_intention_request' );
		$request->set_hook_args( $payment_information, $should_save_in_platform_account, false );
		return $request->send();
	}

	/**
	 * Handle AJAX request for creating a setup intent when adding cards using the my account page.
	 *
	 * @throws Add_Payment_Method_Exception - If nonce or setup intent is invalid.
	 */
	public function create_setup_intent_ajax() {
		try {
			if ( ! check_ajax_referer( 'wcpay_create_setup_intent_nonce', false, false ) ) {
				throw new Add_Payment_Method_Exception(
					__( "We're not able to add this payment method. Please refresh the page and try again.", 'woocommerce-payments' ),
					'invalid_referrer'
				);
			}

			if ( ! $this->is_enabled() ) {
				throw new Add_Payment_Method_Exception(
					__( "We're not able to add this payment method. Please try again later.", 'woocommerce-payments' ),
					'gateway_disabled'
				);
			}

			if ( ! $this->is_saved_cards_enabled() ) {
				throw new Add_Payment_Method_Exception(
					__( "We're not able to add this payment method. Please try again later.", 'woocommerce-payments' ),
					'saved_cards_disabled'
				);
			}

			// The fraud prevention token lives in the session, which isn't loaded for every admin-ajax request.
			WC()->initialize_session();

			$fraud_prevention_service = Fraud_Prevention_Service::get_instance();
			$fraud_token              = isset( $_POST['wcpay-fraud-prevention-token'] ) ? wc_clean( wp_unslash( $_POST['wcpay-fraud-prevention-token'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $fraud_prevention_service->is_enabled() && ! $fraud_prevention_service->verify_token( $fraud_token ) ) {
				throw new Fraud_Prevention_Enabled_Exception(
					__( "We're not able to add this payment method. Please refresh the page and try again.", 'woocommerce-payments' ),
					'fraud_prevention_enabled'
				);
			}

			if ( WC_Rate_Limiter::retried_too_soon( 'add_payment_method_' . get_current_user_id() ) ) {
				throw new Add_Payment_Method_Exception(
					__( 'You cannot add a new payment method so soon after the previous one. Please try again later.', 'woocommerce-payments' ),
					'retried_too_soon'
				);
			}

			$setup_intent        = $this->create_and_confirm_setup_intent();
			$setup_intent_output = [
				'id'            => $setup_intent->get_id(),
				'status'        => $setup_intent->get_status(),
				'client_secret' => $setup_intent->get_client_secret(),
			];

			wp_send_json_success( $setup_intent_output, 200 );
		} catch ( Exception $e ) {
			// Send back error so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => WC_Payments_Utils::get_filtered_error_message( $e ),
					],
				],
				WC_Payments_Utils::get_filtered_error_status_code( $e )
			);
		}
	}

	/**
	 * Returns a formatted token list for a user.
	 *
	 * @param int         $user_id The user ID.
	 * @param string|null $gateway_id Optional gateway ID to filter tokens. Defaults to card gateway.
	 */
	protected function get_user_formatted_tokens_array( $user_id, $gateway_id = null ) {
		$tokens = WC_Payment_Tokens::get_tokens(
			[
				'user_id'    => $user_id,
				'gateway_id' => $gateway_id ?? self::GATEWAY_ID,
				'limit'      => self::USER_FORMATTED_TOKENS_LIMIT,
			]
		);

		return array_map(
			static function ( WC_Payment_Token $token ): array {
				// ensures that Google Pay/Apple Pay methods display "Google Pay Visa ending in 1234",
				// instead of just "Visa ending in 1234".
				$wallet_type    = $token->get_meta( '_wcpay_wallet_type', true );
				$name           = $token->get_display_name();
				$payment_method = WC_Payments::get_payment_method_by_id( $wallet_type );
				if ( $payment_method && method_exists( $payment_method, 'get_title' ) ) {
					$name = join( ' ', [ $payment_method->get_title(), $name ] );
				}

				return [
					'tokenId'         => $token->get_id(),
					'paymentMethodId' => $token->get_token(),
					'isDefault'       => $token->get_is_default(),
					'displayName'     => $name,
				];
			},
			array_values( $tokens )
		);
	}

	/**
	 * Checks whether the gateway is enabled.
	 *
	 * @return bool The result.
	 */
	public function is_enabled() {
		return 'yes' === $this->get_option( 'enabled' );
	}

	/**
	 * Disables gateway.
	 */
	public function disable() {
		$this->update_option( 'enabled', 'no' );
	}

	/**
	 * Enables gateway.
	 */
	public function enable() {
		$this->update_option( 'enabled', 'yes' );
	}

	/**
	 * Returns the list of enabled payment method types for UPE.
	 *
	 * @return string[]
	 */
	public function get_upe_enabled_payment_method_ids() {
		return $this->get_option(
			'upe_enabled_payment_method_ids',
			[
				Payment_Method::CARD,
			]
		);
	}

	/**
	 * Returns the list of statuses and capabilities available for UPE payment methods in the cached account.
	 *
	 * @return mixed[] The payment method statuses.
	 */
	public function get_upe_enabled_payment_method_statuses() {
		$account_data = $this->account->get_cached_account_data();
		$capabilities = $account_data['capabilities'] ?? [];
		$requirements = $account_data['capability_requirements'] ?? [];
		$statuses     = [];

		if ( $capabilities ) {
			foreach ( $capabilities as $capability_id => $status ) {
				$statuses[ $capability_id ] = [
					'status'       => $status,
					'requirements' => $requirements[ $capability_id ] ?? [],
				];
			}
		}

		return 0 === count( $statuses ) ? [
			'card_payments' => [
				'status'       => 'active',
				'requirements' => [],
			],
		] : $statuses;
	}

	/**
	 * Returns the mapping list between capability keys and payment type keys
	 *
	 * @return string[]
	 */
	public function get_payment_method_capability_key_map(): array {
		return $this->payment_method_capability_key_map;
	}

	/**
	 * Updates the account cache with the new payment method status, until it gets fetched again from the server.
	 *
	 * @return  void
	 */
	public function refresh_cached_account_data() {
		$this->account->refresh_account_data();
	}

	/**
	 * Updates the cached account data.
	 *
	 * @param string $property Property to update.
	 * @param mixed  $data     Data to update.
	 */
	public function update_cached_account_data( $property, $data ) {
		$this->account->update_account_data( $property, $data );
	}

	/**
	 * Returns the Stripe payment type of the selected payment method.
	 *
	 * @return string
	 */
	public function get_selected_stripe_payment_type_id() {
		return $this->stripe_id;
	}

	/**
	 * Returns the list of enabled payment method types for UPE that are available based on the manual capture setting.
	 *
	 * @return string[]
	 */
	public function get_upe_enabled_payment_method_ids_based_on_manual_capture() {
		if ( ! $this->is_manual_capture_enabled() ) {
			return $this->get_upe_enabled_payment_method_ids();
		}

		return array_filter(
			$this->get_upe_enabled_payment_method_ids(),
			function ( $payment_method_id ) {
				// Link follows the card's capture behavior.
				if ( Payment_Method::LINK === $payment_method_id ) {
					return true;
				}

				$payment_method = $this->payment_methods[ $payment_method_id ] ?? null;
				return null !== $payment_method && $payment_method->allows_manual_capture();
			}
		);
	}

	/**
	 * Returns the list of enabled payment method types that will function with the current checkout.
	 *
	 * @param string $order_id optional Order ID.
	 * @param bool   $force_currency_check optional Whether the currency check is required even if is_admin().
	 *
	 * @return string[]
	 */
	public function get_payment_method_ids_enabled_at_checkout( $order_id = null, $force_currency_check = false ) {
		return $this->filter_payment_method_ids_enabled_at_checkout( $order_id, $force_currency_check, false );
	}

	/**
	 * Returns the payment method types that would function with the current checkout if the order total were within their amount limits.
	 *
	 * @return string[]
	 */
	public function get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits() {
		return $this->filter_payment_method_ids_enabled_at_checkout( null, false, true );
	}

	/**
	 * Returns the list of enabled payment method types that will function with the current checkout filtered by fees.
	 *
	 * @param string $order_id optional Order ID.
	 * @param bool   $force_currency_check optional Whether the currency check is required even if is_admin().
	 * @return string[]
	 */
	public function get_payment_method_ids_enabled_at_checkout_filtered_by_fees( $order_id = null, $force_currency_check = false ) {
		$enabled_payment_methods = $this->get_payment_method_ids_enabled_at_checkout( $order_id, $force_currency_check );
		$methods_with_fees       = array_keys( $this->account->get_fees() );

		return array_values( array_intersect( $enabled_payment_methods, $methods_with_fees ) );
	}

	/**
	 * Returns the list of available payment method types for UPE.
	 * See https://stripe.com/docs/stripe-js/payment-element#web-create-payment-intent for a complete list.
	 *
	 * @return string[]
	 */
	public function get_upe_available_payment_methods() {
		$available_methods = [];

		$payment_method_definitions = PaymentMethodDefinitionRegistry::instance()->get_all_payment_method_definitions();

		foreach ( $payment_method_definitions as $definition_class ) {
			$available_methods[] = $definition_class::get_id();
		}

		/**
		 * Filters the list of available UPE payment methods.
		 *
		 * @since 2.5.0
		 *
		 * @param array $available_methods Available UPE payment method IDs.
		 */
		$available_methods = apply_filters( 'wcpay_upe_available_payment_methods', $available_methods );
		$available_methods = array_values( $available_methods );

		$methods_with_fees = array_keys( $this->account->get_fees() );

		// Google Pay and Apple Pay use card payment fees, so if card is available, they should be too.
		if ( in_array( 'card', $methods_with_fees, true ) ) {
			if ( in_array( 'google_pay', $available_methods, true ) ) {
				$methods_with_fees[] = 'google_pay';
			}
			if ( in_array( 'apple_pay', $available_methods, true ) ) {
				$methods_with_fees[] = 'apple_pay';
			}
		}

		return array_values( array_intersect( $available_methods, $methods_with_fees ) );
	}



	/**
	 * Returns true if the code returned from the API represents an error that should be rate-limited.
	 *
	 * @param string $error_code The error code returned from the API.
	 *
	 * @return bool Whether the rate limiter should be bumped.
	 */
	protected function should_bump_rate_limiter( string $error_code ): bool {
		return in_array( $error_code, [ 'card_declined', 'incorrect_number', 'incorrect_cvc' ], true );
	}

	/**
	 * Returns boolean for whether payment gateway supports saved payments.
	 *
	 * @return bool True, if gateway supports saved payments. False, otherwise.
	 */
	public function should_support_saved_payments() {
		return $this->is_enabled_for_saved_payments( $this->stripe_id );
	}

	/**
	 * Returns true when viewing payment methods page.
	 *
	 * @return bool
	 */
	private function is_payment_methods_page() {
		global $wp;

		$page_id = wc_get_page_id( 'myaccount' );

		return ( $page_id && is_page( $page_id ) && ( isset( $wp->query_vars['payment-methods'] ) ) );
	}

	/**
	 * Verifies that the proper intent is used to process the order.
	 *
	 * @param WC_Order $order The order object based on the order_id received from the request.
	 * @param string   $intent_id_from_request The intent ID received from the request.
	 *
	 * @return bool True if the proper intent is used to process the order, false otherwise.
	 */
	public function is_proper_intent_used_with_order( $order, $intent_id_from_request ) {
		$intent_id_attached_to_order = $this->order_service->get_intent_id_for_order( $order );
		if ( ! hash_equals( $intent_id_attached_to_order, $intent_id_from_request ) ) {
			Logger::error(
				sprintf(
					'Intent ID mismatch. Received in request: %1$s. Attached to order: %2$s. Order ID: %3$d',
					$intent_id_from_request,
					$intent_id_attached_to_order,
					$order->get_id()
				)
			);
			return false;
		}
		return true;
	}

	/**
	 * True if the request contains the values that indicates a redirection after a successful setup intent creation.
	 *
	 * @return bool
	 */
	public function is_setup_intent_success_creation_redirection() {
		return ! empty( $_GET['setup_intent_client_secret'] ) && // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			! empty( $_GET['setup_intent'] ) && // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			! empty( $_GET['redirect_status'] ) && // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'succeeded' === $_GET['redirect_status']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Function to be used with array_filter
	 * to filter UPE payment methods that support saved payments
	 *
	 * @param string $payment_method_id Stripe payment method.
	 *
	 * @return bool
	 */
	public function is_enabled_for_saved_payments( $payment_method_id ) {
		$payment_method = $this->get_selected_payment_method( $payment_method_id );
		if ( ! $payment_method ) {
			return false;
		}
		return $payment_method->is_reusable()
			&& ( is_admin() || $payment_method->is_currency_valid( $this->get_account_domestic_currency() ) );
	}

	/**
	 * Gets UPE_Payment_Method instance from ID.
	 *
	 * @param string $payment_method_type Stripe payment method type ID.
	 * @return UPE_Payment_Method|false UPE payment method instance.
	 */
	public function get_selected_payment_method( $payment_method_type ) {
		return WC_Payments::get_payment_method_by_id( $payment_method_type );
	}

	/**
	 * Return the payment method type from the payment method details.
	 *
	 * @param array $payment_method_details Payment method details.
	 * @return string|null Payment method type or nothing.
	 */
	private function get_payment_method_type_from_payment_details( $payment_method_details ) {
		$type = $payment_method_details['type'] ?? null;

		if ( self::is_link_card_wallet( $type, $payment_method_details ) ) {
			return Payment_Method::LINK;
		}

		return $type;
	}

	/**
	 * Check if charge payment_method_details represent a Link payment.
	 *
	 * Stripe returns type='card' for Link payments because Link wraps a stored card,
	 * but includes card.wallet.type='link' to identify it.
	 *
	 * @param string|null $payment_method_type The payment method type from Stripe.
	 * @param array|bool  $payment_method_details The payment method details from the charge.
	 * @return bool True if this is a Link payment disguised as a card.
	 */
	public static function is_link_card_wallet( $payment_method_type, $payment_method_details ) {
		return 'card' === $payment_method_type
			&& is_array( $payment_method_details )
			&& 'link' === ( $payment_method_details['card']['wallet']['type'] ?? null );
	}

	/**
	 * Stores the card brand and last 4 digits on the order from the charge's payment method details,
	 * so order/email displays and reporting reflect the actual card used. Also caches the full payment
	 * method details for reuse (see below). No-op when the details are unavailable or the payment method
	 * does not carry card information (e.g. redirect methods, Link).
	 *
	 * @param WC_Order    $order                  The order to store the meta on.
	 * @param string|null $payment_method_type    The Stripe payment method type (e.g. 'card', 'amazon_pay').
	 * @param array|false $payment_method_details The charge's payment method details, or false when unavailable.
	 */
	private function store_card_details_meta_for_order( $order, $payment_method_type, $payment_method_details ) {
		if ( ! is_array( $payment_method_details ) ) {
			return;
		}

		// Stripe reports Link as type='card' with card.wallet.type='link'. Link wraps a card but must not
		// persist the underlying card's brand/last4 as the order's card meta. The positive-payment path
		// normalizes the type to Payment_Method::LINK before calling; guarding here keeps every caller
		// consistent — including the $0 SetupIntent paths, where the type stays 'card'. WOOPMNT-2882.
		if ( self::is_link_card_wallet( $payment_method_type, $payment_method_details ) ) {
			return;
		}

		// Cache the full payment method details so a later get_card_info() reuse (e.g. an order-details
		// render) hits this cache instead of firing a second get_payment_method() lookup. The positive-charge
		// paths already persist this via the charge in attach_intent_info_to_order(), which runs before this;
		// only the no-charge $0 paths reach here with it unset. Guarded on absence so we never overwrite the
		// charge's details, and placed after the Link guard above so a Link payment never caches the
		// underlying card here. WOOPMNT-2882.
		if ( null === $this->order_service->get_payment_method_details( $order ) ) {
			$this->order_service->store_payment_method_details( $order, $payment_method_details );
		}

		if ( 'card' === $payment_method_type && isset( $payment_method_details['card']['last4'] ) ) {
			$order->add_meta_data( 'last4', $payment_method_details['card']['last4'], true );
			if ( isset( $payment_method_details['card']['brand'] ) ) {
				$order->add_meta_data( '_card_brand', $payment_method_details['card']['brand'], true );
			}
			$order->save_meta_data();
		}

		if ( 'amazon_pay' === $payment_method_type
			&& isset( $payment_method_details['amazon_pay']['funding']['card']['last4'] ) ) {
			$funding_card = $payment_method_details['amazon_pay']['funding']['card'];
			$order->add_meta_data( 'last4', $funding_card['last4'], true );
			if ( isset( $funding_card['brand'] ) ) {
				$order->add_meta_data( '_card_brand', strtolower( $funding_card['brand'] ), true );
			}
			$order->save_meta_data();
		}
	}

	/**
	 * Whether the payment came from a wallet: an Express Checkout Element button, which posts its type, or
	 * Apple Pay, Google Pay or Amazon Pay listed among the payment methods, processed by its own gateway.
	 * Only these need the confirmed payment method to title an order before it has a charge.
	 *
	 * @return bool
	 */
	private function is_express_checkout_payment(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only decides whether to read the payment method from Stripe.
		return ! empty( $_POST['express_payment_type'] ) || $this->payment_method->is_express_checkout();
	}

	/**
	 * Whether an Express Checkout Element button other than Amazon Pay posted the payment. Every such
	 * wallet (Apple Pay, Google Pay, Link) pays by card; only Amazon Pay is its own payment method.
	 *
	 * @return bool
	 */
	private function is_express_button_payment_by_card(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only picks the fallback title when the payment method lookup fails.
		$express_payment_type = isset( $_POST['express_payment_type'] ) ? sanitize_key( wp_unslash( $_POST['express_payment_type'] ) ) : '';
		return '' !== $express_payment_type && Payment_Method::AMAZON_PAY !== $express_payment_type;
	}

	/**
	 * Fetches the card-identifying details of the confirmed payment method, for an order with no charge to
	 * read them from: a $0 order confirming a SetupIntent (new card) or taking the no-intent branch
	 * (already-saved card), see WOOPMNT-2882, or a payment still awaiting authentication, see WOOPMNT-6783.
	 * Without this the order/subscription/email would fall back to a generic "Card", or to the wrong method.
	 * Returns false on any failure so callers keep their fallback title.
	 *
	 * @param string|null $payment_method_id The confirmed payment method ID.
	 * @return array|false The payment method details (e.g. [ 'type' => 'card', 'card' => [...] ]), or false.
	 */
	private function get_confirmed_payment_method_details( $payment_method_id ) {
		if ( empty( $payment_method_id ) ) {
			return false;
		}

		// Catch \Exception (not just API_Exception): branding is a display enhancement, so a lookup failure
		// of any kind must degrade to the fallback title rather than break the checkout that calls this
		// before payment_complete(). See WOOPMNT-2882.
		try {
			$payment_method_details = $this->payments_api_client->get_payment_method( $payment_method_id );
			return ( is_array( $payment_method_details ) && isset( $payment_method_details['type'] ) ) ? $payment_method_details : false;
		} catch ( \Exception $e ) {
			Logger::exception( 'Could not fetch payment method to brand the order title.', $e, [ 'payment_method_id' => $payment_method_id ] );
			return false;
		}
	}

	/**
	 * Get the payment method used with a setup intent.
	 *
	 * @param WC_Payments_API_Setup_Intention $intent The PaymentIntent object.
	 * @param WC_Payment_Token                $token The payment token.
	 * @return string|null The payment method type.
	 */
	private function get_payment_method_type_for_setup_intent( $intent, $token ) {
		return 'wcpay_link' !== $token->get_type() ? $intent->get_payment_method_type() : LinkDefinition::get_id();
	}

	/**
	 * Resolves the user that should own a payment token for an order.
	 *
	 * @param WC_Order     $order The order.
	 * @param WP_User|null $user  The preferred user.
	 * @return WP_User|false
	 */
	private function get_payment_token_user_for_order( $order, $user = null ) {
		if ( $user instanceof WP_User && ! empty( $user->ID ) ) {
			return $user;
		}

		return $order->get_user();
	}

	/**
	 * This function wraps WC_Payments::get_payment_method_map, useful for unit testing.
	 *
	 * @return array Array of UPE_Payment_Method instances.
	 */
	public function wc_payments_get_payment_method_map() {
		return WC_Payments::get_payment_method_map();
	}

	/**
	 * Returns the payment methods for this gateway.
	 *
	 * @return array|UPE_Payment_Method[]
	 */
	public function get_payment_methods() {
		return $this->payment_methods;
	}

	/**
	 * Returns the UPE payment method for the gateway.
	 *
	 * @return UPE_Payment_Method
	 */
	public function get_payment_method() {
		return $this->payment_method;
	}

	/**
	 * Returns Stripe payment method type ID.
	 *
	 * @return string
	 */
	public function get_stripe_id() {
		return $this->stripe_id;
	}

	/**
	 * This function wraps WC_Payments::get_payment_gateway_by_id, useful for unit testing.
	 *
	 * @param string $payment_method_id Stripe payment method type ID.
	 * @return false|WC_Payment_Gateway_WCPay Matching UPE Payment Gateway instance.
	 */
	public function wc_payments_get_payment_gateway_by_id( $payment_method_id ) {
		return WC_Payments::get_payment_gateway_by_id( $payment_method_id );
	}

	/**
	 * This function wraps WC_Payments::get_payment_method_by_id, useful for unit testing.
	 *
	 * @param string $payment_method_id Stripe payment method type ID.
	 * @return false|UPE_Payment_Method Matching UPE Payment Method instance.
	 */
	public function wc_payments_get_payment_method_by_id( $payment_method_id ) {
		return WC_Payments::get_payment_method_by_id( $payment_method_id );
	}

	/**
	 * Returns the appropriate icon URL for the payment method.
	 *
	 * @return string
	 */
	public function get_theme_icon() {
		return $this->payment_method->get_icon();
	}

	/**
	 * Get the gateway's method description.
	 * Returns payment method specific description for non-card gateways,
	 * or the general WooPayments description for the main card gateway.
	 *
	 * @return string
	 */
	public function get_method_description() {
		// For non-card payment methods, return the specific payment method description.
		if ( 'card' !== $this->stripe_id ) {
			return $this->payment_method->get_description( $this->get_account_country() );
		}

		// For the main card gateway, return the general WooPayments description.
		$description = sprintf(
			/* translators: %1$s: WooPayments */
			__(
				'%1$s gives your store flexibility to accept credit cards, debit cards, and Apple Pay. Enable popular local payment methods and other digital wallets like Google Pay to give customers even more choice.',
				'woocommerce-payments'
			),
			'WooPayments'
		);

		if ( WooPay_Utilities::is_store_country_available() ) {
			$description = sprintf(
				/* translators: %s: WooPay,  */
				__(
					'Payments made simple — including %s, a new express checkout feature.',
					'woocommerce-payments'
				),
				'WooPay'
			);
		}

		return $description;
	}

	/**
	 * Calls duplicate payment methods detection service to find duplicates.
	 * This method acts as a wrapper. The approach should be reverted once
	 * https://github.com/Automattic/woocommerce-payments/issues/7464 is resolved.
	 */
	public function find_duplicates() {
		return $this->duplicate_payment_methods_detection_service->find_duplicates();
	}

	/**
	 * Finds the enabled gateways of other plugins that offer a payment method.
	 *
	 * @param string $payment_method_id Payment method ID, e.g. `klarna`.
	 *
	 * @return string[] Gateway IDs.
	 */
	public function find_other_plugin_gateways( string $payment_method_id ): array {
		return $this->duplicate_payment_methods_detection_service->find_other_plugin_gateways( $payment_method_id );
	}

	/**
	 * Get the recommended payment methods list.
	 *
	 * @param string $country_code Optional. The business location country code. Provide a 2-letter ISO country code.
	 *                             If not provided, the account country will be used if the account is connected.
	 *                             Otherwise, the store's base country will be used.
	 *
	 * @return array List of recommended payment methods for the given country.
	 *               Empty array if there are no recommendations available.
	 *               Each item in the array should be an associative array with at least the following entries:
	 *               - @string id: The payment method ID.
	 *               - @string title: The payment method title/name.
	 *               - @bool enabled: Whether the payment method is enabled.
	 *               - @int order/priority: The order/priority of the payment method.
	 */
	public function get_recommended_payment_methods( string $country_code = '' ): array {
		if ( empty( $country_code ) ) {
			// If the account is connected, use the account country.
			if ( $this->account->is_provider_connected() ) {
				$country_code = $this->get_account_country();
			} else {
				// If the account is not connected, use the store's base country.
				$country_code = WC()->countries->get_base_country();
			}
		}

		return $this->account->get_recommended_payment_methods( $country_code );
	}

	/**
	 * Determine whether redirection is needed for the non-card UPE payment method.
	 *
	 * @param array $payment_methods The list of payment methods used for the order processing, usually consists of one method only.
	 * @return boolean True if the array contains a redirect-based payment method. False otherwise.
	 */
	private function upe_needs_redirection( $payment_methods ) {
		// Payment methods that require redirect (customer leaves the site to authorize).
		$redirect_payment_methods = [ 'amazon_pay' ];

		// Check if any redirect-based payment method is in the array.
		if ( array_intersect( $redirect_payment_methods, $payment_methods ) ) {
			return true;
		}

		// Original logic: single non-card payment method.
		return 1 === count( $payment_methods ) && 'card' !== $payment_methods[0];
	}

	/**
	 * Get the Stripe PaymentMethod types allowed for express checkout payments.
	 *
	 * Dynamically built from the payment method definitions registry by filtering
	 * for EXPRESS_CHECKOUT capability and checking gateway availability.
	 *
	 * @return string[] Allowed Stripe PaymentMethod type strings (e.g., ['card', 'amazon_pay']).
	 */
	private function get_allowed_express_payment_method_types(): array {
		$allowed = [];

		// Google Pay and Apple Pay use 'card' as their Stripe payment method type.
		// Check via is_payment_request_enabled() on the main gateway rather than
		// looking up split gateways, which may fail availability checks designed
		// for regular checkout gateways (e.g., is_available_for_express_checkout()).
		if ( $this->is_payment_request_enabled() ) {
			$allowed[] = 'card';
		}

		// Check other express checkout methods (e.g., Amazon Pay) via their split gateways.
		$registry    = PaymentMethodDefinitionRegistry::instance();
		$definitions = $registry->get_all_payment_method_definitions();

		foreach ( $definitions as $definition_class ) {
			if ( ! PaymentMethodUtils::is_express_checkout( $definition_class ) ) {
				continue;
			}

			// Skip methods that use 'card' — already handled above.
			if ( 'card' === $definition_class::get_stripe_payment_method_type() ) {
				continue;
			}

			$gateway = $this->wc_payments_get_payment_gateway_by_id( $definition_class::get_id() );
			if ( ! $gateway || ! $gateway->is_enabled() || ! $gateway->is_available_for_express_checkout() ) {
				continue;
			}

			$allowed[] = $definition_class::get_stripe_payment_method_type();
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * Handles the shipping requirement for Afterpay payments.
	 *
	 * This method extracts the shipping and billing data from the order and sets the appropriate
	 * shipping data for the Afterpay payment request. If neither shipping nor billing data is valid
	 * for shipping, an exception is thrown.
	 *
	 * @param WC_Order                     $order    The order object containing shipping and billing information.
	 * @param Create_And_Confirm_Intention $request The Afterpay payment request object to set shipping data on.
	 *
	 * @throws Invalid_Address_Exception If neither shipping nor billing address is valid for Afterpay payments.
	 * @return void
	 */
	private function handle_afterpay_shipping_requirement( WC_Order $order, Create_And_Confirm_Intention $request ): void {
		$shipping_data = $this->retrieve_usable_shipping_data_from_order( $order );
		if ( $shipping_data ) {
			$request->set_shipping( $shipping_data );
			return;
		}

		throw new Invalid_Address_Exception( __( 'A valid shipping address is required for Afterpay payments.', 'woocommerce-payments' ) );
	}

	/**
	 * Retrieves the usable shipping data from the order (either from the shipping or billing details).
	 * Returns null if there are no usable addresses.
	 *
	 * @param WC_Order $order The order object.
	 * @return null|array
	 */
	private function retrieve_usable_shipping_data_from_order( WC_Order $order ): ?array {
		$wc_locale_data = WC()->countries->get_country_locale();

		$check_if_usable = function ( array $address ) use ( $wc_locale_data ): bool {
			if ( ! isset( $address['country'] ) ) {
				return false;
			}
			if ( $address['country'] && isset( $wc_locale_data[ $address['country'] ] ) ) {
				$country_locale_data = $wc_locale_data[ $address['country'] ];
				$fields_to_check     = [
					'state'     => 'state',
					'city'      => 'city',
					'postcode'  => 'postal_code',
					'address_1' => 'line1',
				];

				foreach ( $fields_to_check as $locale_field => $address_field ) {
					$is_field_required = (
						! isset( $country_locale_data[ $locale_field ] ) ||
						! isset( $country_locale_data[ $locale_field ]['required'] ) ||
						$country_locale_data[ $locale_field ]['required']
					);

					if ( $is_field_required && ! $address[ $address_field ] ) {
						return false;
					}
				}

				return true;
			}

			return $address['country'] && $address['state'] && $address['city'] && $address['postal_code'] && $address['line1'];
		};

		$shipping_data = $this->order_service->get_shipping_data_from_order( $order );
		if ( $check_if_usable( $shipping_data['address'] ) ) {
			return $shipping_data;
		}

		// Afterpay fails if we send more parameters than expected in the
		// shipping address. This ensures that we only send the name and address
		// fields, as in get_shipping_data_from_order.
		$billing_data = $this->order_service->get_billing_data_from_order( $order );
		if ( $check_if_usable( $billing_data['address'] ) ) {
			return [
				'name'    => $billing_data['name'] ?? '',
				'address' => $billing_data['address'] ?? [],
			];
		}

		return null;
	}

	/**
	 * Sends an intent request with automatic recovery for missing Stripe customers.
	 *
	 * If Stripe can't find the customer, retries with the user's customer for saved
	 * payment methods, or with a new customer otherwise.
	 *
	 * @param mixed               $request             The intent request object (payment or setup).
	 * @param WC_Order            $order               The order being processed.
	 * @param WP_User             $user                The user associated with the order.
	 * @param string              $customer_id         The current Stripe customer ID (updated by reference on recovery).
	 * @param Payment_Information $payment_information The payment details used by the request.
	 *
	 * @return mixed The intent response.
	 * @throws API_Exception If the error is not a missing customer error.
	 */
	private function send_intent_request_with_customer_recovery( $request, WC_Order $order, WP_User $user, string &$customer_id, Payment_Information $payment_information ) {
		try {
			return $request->send();
		} catch ( API_Exception $e ) {
			if ( ! $this->is_missing_customer_error( $e ) ) {
				throw $e;
			}

			if ( $payment_information->is_using_saved_payment_method() ) {
				// A new customer has no saved cards, so it can't pay with this one.
				// Stripe rejects the retry if the card isn't the user's.
				$stale_customer_id = $customer_id;
				$user_customer_id  = $this->customer_service->get_customer_id_by_user_id( $user->ID );
				if ( ! $user_customer_id || $user_customer_id === $stale_customer_id ) {
					throw $e;
				}

				Logger::info( 'Customer not found during intent creation. Retrying with the customer linked to the user.' );
				$request->set_customer( $user_customer_id );
				$intent      = $request->send();
				$customer_id = $user_customer_id;
				$this->order_service->set_customer_id_for_order( $order, $customer_id );
				$this->replace_stale_subscription_customer_id( $order, $payment_information->get_payment_method(), $stale_customer_id, $customer_id );
				return $intent;
			}

			Logger::info( 'Customer not found during intent creation. Recreating customer and retrying.' );

			$customer_data = WC_Payments_Customer_Service::map_customer_data( $order, new WC_Customer( $user->ID ) );
			$customer_id   = $this->customer_service->recreate_customer_for_user( $user, $customer_data );

			$this->order_service->set_customer_id_for_order( $order, $customer_id );

			$request->set_customer( $customer_id );
			return $request->send();
		}
	}

	/**
	 * Checks whether an API error reports the Stripe customer itself as missing.
	 *
	 * `resource_missing` also covers other objects, so only the object named after "No such" counts.
	 *
	 * @param API_Exception $e The exception thrown by the intent request.
	 *
	 * @return bool True when the missing resource is the customer.
	 */
	private function is_missing_customer_error( API_Exception $e ): bool {
		if ( 'resource_missing' !== $e->get_error_code() ) {
			return false;
		}

		return 1 === preg_match( '/No such (\w+)/', $e->getMessage(), $missing ) && 'customer' === strtolower( $missing[1] );
	}

	/**
	 * Modifies the create intent parameters when processing a payment.
	 *
	 * If the selected Stripe payment type is AFTERPAY, it updates the shipping data in the request.
	 *
	 * @param Create_And_Confirm_Intention $request               The request object for creating and confirming intention.
	 * @param Payment_Information          $payment_information   The payment information object.
	 * @param WC_Order                     $order                 The order object.
	 * @throws Invalid_Address_Exception
	 *
	 * @return void
	 */
	protected function modify_create_intent_parameters_when_processing_payment( Create_And_Confirm_Intention $request, Payment_Information $payment_information, WC_Order $order ): void {
		if ( Payment_Method::AFTERPAY === $this->get_selected_stripe_payment_type_id() ) {
			$this->handle_afterpay_shipping_requirement( $order, $request );
		}
	}

	/**
	 * AJAX-aware variant of {@see is_changing_payment_method_for_subscription()}.
	 *
	 * The `update_order_status` AJAX endpoint receives an explicit `is_changing_payment`
	 * POST flag that reflects the intent of the client request. When that flag is present
	 * we trust it; otherwise we fall back to the trait's live `$_GET`-based detection.
	 *
	 * @param bool|null     $is_changing_payment Explicit flag from the current request, or null to rely on the trait.
	 * @param WC_Order|null $order               Optional. The order being processed; a subscription is always a card change.
	 * @return bool
	 */
	private function is_changing_payment_method_for_subscription_from_request( ?bool $is_changing_payment = null, $order = null ): bool {
		// A subscription is always a payment method change, whatever the request flag says.
		if ( null !== $order && $this->is_changing_payment_method_for_subscription( $order ) ) {
			return true;
		}
		return $is_changing_payment ?? $this->is_changing_payment_method_for_subscription();
	}

	/**
	 * Notify listeners after attaching a newly confirmed subscription payment method.
	 *
	 * @param WC_Order    $subscription      Subscription whose payment method changed.
	 * @param string|null $payment_method_id Payment method confirmed by the SetupIntent.
	 * @throws Exception When the confirmed payment method was not saved on the subscription.
	 */
	private function notify_subscription_payment_method_change( $subscription, ?string $payment_method_id ): void {
		$token = $this->get_payment_token( $subscription );
		if ( ! $token || ! $payment_method_id || $token->get_token() !== $payment_method_id ) {
			throw new Exception( __( 'Unable to save payment method for subscription. Please try again or use a different payment method.', 'woocommerce-payments' ) );
		}

		/** This action is documented in includes/class-wc-payment-gateway-wcpay.php. */
		do_action( 'woocommerce_payments_changed_subscription_payment_method', $subscription, $token );
	}

	/**
	 * Returns the list of enabled payment method types that will function with the current checkout.
	 *
	 * @param string|null $order_id             Order ID.
	 * @param bool        $force_currency_check Whether the currency check is required even if is_admin().
	 * @param bool        $skip_amount_limits   Whether to ignore the payment methods' amount limits.
	 *
	 * @return string[]
	 */
	private function filter_payment_method_ids_enabled_at_checkout( $order_id, $force_currency_check, $skip_amount_limits ) {
		$upe_enabled_payment_methods = $this->get_upe_enabled_payment_method_ids_based_on_manual_capture();
		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			$force_currency_check = true;
		}

		$enabled_payment_methods = [];
		$active_payment_methods  = $this->get_upe_enabled_payment_method_statuses();

		// The same for every method, so read once per call, on first use. A change to the account during the loop is not seen.
		$account_country           = null;
		$account_domestic_currency = null;

		// When creating a payment intent, we need to ensure the currency is matching
		// with the payment methods which are sent with the payment intent request, otherwise
		// Stripe returns an error.

		// In order to allow payment methods to be displayed in admin pages (e.g. blocks editor),
		// we need to skip the currency check (unless force_currency_check is true).
		// force_currency_check = 0 is_admin = 0 -> skip_currency_check = 0.
		// force_currency_check = 0 is_admin = 1 -> skip_currency_check = 1.
		// force_currency_check = 1 is_admin = 0 -> skip_currency_check = 0.
		// force_currency_check = 1 is_admin = 1 -> skip_currency_check = 0.
		$skip_currency_check = ! $force_currency_check && is_admin();

		foreach ( $upe_enabled_payment_methods as $payment_method_id ) {
			$payment_method_capability_key = $this->payment_method_capability_key_map[ $payment_method_id ] ?? 'undefined_capability_key';
			if ( isset( $this->payment_methods[ $payment_method_id ] ) ) {
				$processing_payment_method = $this->payment_methods[ $payment_method_id ];
				$account_country           = $account_country ?? $this->get_account_country();
				if ( ! $processing_payment_method->is_enabled_at_checkout( $account_country, $skip_currency_check || $skip_amount_limits ) ) {
					continue;
				}

				if ( ! $skip_currency_check ) {
					$account_domestic_currency = $account_domestic_currency ?? $this->get_account_domestic_currency();
					if ( ! $processing_payment_method->is_currency_valid( $account_domestic_currency, $order_id ) ) {
						continue;
					}
				}

				$status = $active_payment_methods[ $payment_method_capability_key ]['status'] ?? null;
				if ( 'active' === $status ) {
					$enabled_payment_methods[] = $payment_method_id;
				}
			}
		}

		// if credit card payment method is not enabled, we don't use stripe link.
		if ( ! in_array( CardDefinition::get_id(), $enabled_payment_methods, true ) ) {
			$enabled_payment_methods = array_diff( $enabled_payment_methods, [ LinkDefinition::get_id() ] );
		}

		return $enabled_payment_methods;
	}
}
