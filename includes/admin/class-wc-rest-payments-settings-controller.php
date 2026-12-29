<?php
/**
 * Class WC_REST_Payments_Settings_Controller
 *
 * @package WooCommerce\Payments\Admin
 */

use WCPay\Constants\Payment_Method;
use WCPay\Constants\Country_Code;
use WCPay\Exceptions\API_Exception;
use WCPay\Fraud_Prevention\Fraud_Risk_Tools;
use WCPay\Constants\Track_Events;
use WCPay\Core\Server\Request\Request_Account_Capability;
use WCPay\Logger;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;
use WCPay\PaymentMethods\Configs\Utils\PaymentMethodUtils;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for settings.
 */
class WC_REST_Payments_Settings_Controller extends WC_Payments_REST_Controller {
	/**
	 * Endpoint path.
	 *
	 * @var string
	 */
	protected $rest_base = 'payments/settings';

	/**
	 * Settings fields whose server errors the client renders inline, next to the field.
	 *
	 * Server errors are returned in the `rest_invalid_param` envelope only for these keys;
	 * all other fields keep the legacy `server_error` shape, which the client shows as a
	 * notice. Keep in sync with the components reading `savingError.data.details` in
	 * `client/settings/`.
	 *
	 * @var string[]
	 */
	const INLINE_ERROR_SETTING_KEYS = [
		'account_statement_descriptor',
		'account_business_support_email',
		'account_business_support_phone',
		'account_communications_email',
	];

	/**
	 * Instance of WC_Payment_Gateway_WCPay.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $wcpay_gateway;

	/**
	 * WC_Payments_Account instance to get information about the account
	 *
	 * @var WC_Payments_Account
	 */
	protected $account;

	/**
	 * WC_Payments_PM_Promotions_Service instance for payment method promotions.
	 *
	 * @var WC_Payments_PM_Promotions_Service
	 */
	private $pm_promotions_service;

	/**
	 * WC_REST_Payments_Settings_Controller constructor.
	 *
	 * @param WC_Payments_API_Client            $api_client            WC_Payments_API_Client instance.
	 * @param WC_Payment_Gateway_WCPay          $wcpay_gateway         WC_Payment_Gateway_WCPay instance.
	 * @param WC_Payments_Account               $account               Account class instance.
	 * @param WC_Payments_PM_Promotions_Service $pm_promotions_service PM Promotions Service instance.
	 */
	public function __construct(
		WC_Payments_API_Client $api_client,
		WC_Payment_Gateway_WCPay $wcpay_gateway,
		WC_Payments_Account $account,
		WC_Payments_PM_Promotions_Service $pm_promotions_service
	) {
		parent::__construct( $api_client );

		$this->wcpay_gateway         = $wcpay_gateway;
		$this->account               = $account;
		$this->pm_promotions_service = $pm_promotions_service;
	}

	/**
	 * Configure REST API routes.
	 */
	public function register_routes() {
		$wcpay_form_fields = $this->wcpay_gateway->get_form_fields();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_settings' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_settings' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'is_wcpay_enabled'                     => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( 'If %s should be enabled.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'enabled_payment_method_ids'           => [
						'description'       => __( 'Payment method IDs that should be enabled. Other methods will be disabled.', 'woocommerce-payments' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => $this->wcpay_gateway->get_upe_available_payment_methods(),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_manual_capture_enabled'            => [
						'description'       => sprintf(
						/* translators: %s: WooPayments */
							__( 'If %s manual capture of charges should be enabled.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_saved_cards_enabled'               => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( 'If %s "Saved cards" should be enabled.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_test_mode_enabled'                 => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( '%s test mode setting.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_multi_currency_enabled'            => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( '%s Multi-Currency feature flag setting.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_wcpay_subscriptions_enabled'       => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( '%s Subscriptions feature flag setting.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'account_statement_descriptor'         => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( '%s bank account descriptor to be displayed in customers\' bank accounts.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'string',
						'validate_callback' => [ $this, 'validate_statement_descriptor' ],
					],
					'account_business_name'                => [
						'description' => __( 'The customer-facing business name.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_business_url'                 => [
						'description' => __( 'The business’s publicly available website.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_business_support_address'     => [
						'description'       => __( 'A publicly available mailing address for sending support issues to.', 'woocommerce-payments' ),
						'type'              => 'object',
						'validate_callback' => [ $this, 'validate_business_support_address' ],
					],
					'account_business_support_email'       => [
						'description'       => __( 'A publicly available email address for sending support issues to.', 'woocommerce-payments' ),
						'type'              => 'string',
						'validate_callback' => [ $this, 'validate_business_support_email_address' ],
					],
					'account_business_support_phone'       => [
						'description'       => __( 'A publicly available phone number to call with support issues.', 'woocommerce-payments' ),
						'type'              => 'string',
						'validate_callback' => [ $this, 'validate_business_support_phone' ],
					],
					'account_branding_logo'                => [
						'description' => __( 'A logo id for the account that will be used in Checkout', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_branding_icon'                => [
						'description' => __( 'An icon for the account.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_branding_primary_color'       => [
						'description' => __( 'A CSS hex color value representing the primary branding color for this account.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_branding_secondary_color'     => [
						'description' => __( 'A CSS hex color value representing the secondary branding color for this account.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'account_communications_email'         => [
						'description'       => __( 'Email address used for WooPayments communications.', 'woocommerce-payments' ),
						'type'              => 'string',
						'validate_callback' => [ $this, 'validate_account_communications_email' ],
					],
					'deposit_schedule_interval'            => [
						'description' => __( 'An interval for deposit scheduling.', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'deposit_schedule_weekly_anchor'       => [
						'description' => __( 'Weekly anchor for deposit scheduling when interval is set to weekly', 'woocommerce-payments' ),
						'type'        => 'string',
					],
					'deposit_schedule_monthly_anchor'      => [
						'description' => __( 'Monthly anchor for deposit scheduling when interval is set to monthly', 'woocommerce-payments' ),
						'type'        => [ 'integer', 'null' ],
					],
					'is_payment_request_enabled'           => [
						'description'       => sprintf(
							/* translators: %s: WooPayments */
							__( 'If %s express checkouts should be enabled.', 'woocommerce-payments' ),
							'WooPayments'
						),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_express_checkout_in_payment_methods_enabled' => [
						'description'       => __( 'If express checkout methods (Apple Pay, Google Pay, Amazon Pay) should be enabled as options in the payment methods list.', 'woocommerce-payments' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'payment_request_button_type'          => [
						'description'       => __( '1-click checkout button types.', 'woocommerce-payments' ),
						'type'              => 'string',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $wcpay_form_fields['payment_request_button_type']['options'] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'payment_request_button_size'          => [
						'description'       => __( '1-click checkout button sizes.', 'woocommerce-payments' ),
						'type'              => 'string',
						'items'             => [
							'type' => 'string',
							// it can happen that `$wcpay_form_fields['payment_request_button_size']` is empty (in tests) - fixing temporarily.
							'enum' => array_keys( isset( $wcpay_form_fields['payment_request_button_size']['options'] ) ? $wcpay_form_fields['payment_request_button_size']['options'] : [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'payment_request_button_theme'         => [
						'description'       => __( '1-click checkout button themes.', 'woocommerce-payments' ),
						'type'              => 'string',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $wcpay_form_fields['payment_request_button_theme']['options'] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'payment_request_button_border_radius' => [
						'description'       => __( '1-click checkout button border radius.', 'woocommerce-payments' ),
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_woopay_enabled'                    => [
						'description'       => __( 'If WooPay should be enabled.', 'woocommerce-payments' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'woopay_custom_message'                => [
						'description'       => __( 'Custom message to display to WooPay customers.', 'woocommerce-payments' ),
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'woopay_store_logo'                    => [
						'description'       => __( 'Store logo to display to WooPay customers.', 'woocommerce-payments' ),
						'type'              => 'string',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_stripe_billing_enabled'            => [
						'description'       => __( 'If Stripe Billing is enabled.', 'woocommerce-payments' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_migrating_stripe_billing'          => [
						'description'       => __( 'Whether there is a Stripe Billing off-site to on-site billing migration in progress.', 'woocommerce-payments' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'stripe_billing_subscription_count'    => [
						'description'       => __( 'The number of subscriptions using Stripe Billing', 'woocommerce-payments' ),
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'stripe_billing_migrated_count'        => [
						'description'       => __( 'The number of subscriptions migrated from Stripe Billing to on-site billing.', 'woocommerce-payments' ),
						'type'              => 'integer',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_product_methods'     => [
						'description'       => __( 'Express checkout methods enabled on product page.', 'woocommerce-payments' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $wcpay_form_fields['express_checkout_product_methods']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_cart_methods'        => [
						'description'       => __( 'Express checkout methods enabled on cart page.', 'woocommerce-payments' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $wcpay_form_fields['express_checkout_cart_methods']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_checkout_methods'    => [
						'description'       => __( 'Express checkout methods enabled on checkout page.', 'woocommerce-payments' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $wcpay_form_fields['express_checkout_checkout_methods']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'fraud_prevention_proxy_support'       => [
						'description'       => __( 'Whether to trust forwarded proxy headers when deriving the shopper IP and country for fraud filters.', 'woocommerce-payments' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/schedule-stripe-billing-migration',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'schedule_stripe_billing_migration' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Validate the statement descriptor argument.
	 *
	 * @since 4.7.0
	 *
	 * @param mixed           $value The value being validated.
	 * @param WP_REST_Request $request The request made.
	 * @param string          $param The parameter name, used in error messages.
	 * @return true|WP_Error
	 */
	public function validate_statement_descriptor( $value, $request, $param ) {
		$string_validation_result = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $string_validation_result ) {
			return $string_validation_result;
		}

		try {
			$this->wcpay_gateway->validate_account_statement_descriptor_field( 'account_statement_descriptor', $value );
		} catch ( Exception $exception ) {
			return new WP_Error(
				'rest_invalid_pattern',
				$exception->getMessage()
			);
		}

		return true;
	}

	/**
	 * Validate the business support email.
	 *
	 * @param mixed           $value The value being validated.
	 * @param WP_REST_Request $request The request made.
	 * @param string          $param The parameter name, used in error messages.
	 * @return true|WP_Error
	 */
	public function validate_business_support_email_address( $value, WP_REST_Request $request, string $param ) {
		$string_validation_result = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $string_validation_result ) {
			return $string_validation_result;
		}

		if ( '' !== $value && ! is_email( $value ) ) {
			return new WP_Error(
				'rest_invalid_pattern',
				__( 'Error: Invalid email address: ', 'woocommerce-payments' ) . $value
			);
		}

		return true;
	}

	/**
	 * Validate the business support phone.
	 *
	 * @param mixed           $value The value being validated.
	 * @param WP_REST_Request $request The request made.
	 * @param string          $param The parameter name, used in error messages.
	 * @return true|WP_Error
	 */
	public function validate_business_support_phone( $value, WP_REST_Request $request, string $param ) {
		$string_validation_result = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $string_validation_result ) {
			return $string_validation_result;
		}

		if ( '' !== $value && ! WC_Validation::is_phone( $value ) ) {
			return new WP_Error(
				'rest_invalid_pattern',
				__( 'Error: Invalid phone number: ', 'woocommerce-payments' ) . $value
			);
		}

		// Japan accounts require Japanese phone numbers.
		if ( Country_Code::JAPAN === $this->account->get_account_country() ) {
			if ( '+81' !== substr( $value, 0, 3 ) ) {
				return new WP_Error(
					'rest_invalid_pattern',
					__( 'Error: Invalid Japanese phone number: ', 'woocommerce-payments' ) . $value
				);
			}
		}

		return true;
	}

	/**
	 * Validate the business support address.
	 *
	 * @param mixed           $value The value being validated.
	 * @param WP_REST_Request $request The request made.
	 * @param string          $param The parameter name, used in error messages.
	 * @return true|WP_Error
	 */
	public function validate_business_support_address( $value, WP_REST_Request $request, string $param ) {
		$string_validation_result = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $string_validation_result ) {
			return $string_validation_result;
		}

		if ( [] !== $value ) {
			foreach ( $value as $field => $field_value ) {
				if ( ! in_array( $field, [ 'city', 'country', 'line1', 'line2', 'postal_code', 'state' ], true ) ) {
					return new WP_Error(
						'rest_invalid_pattern',
						__( 'Error: Invalid address format!', 'woocommerce-payments' )
					);
				}
			}
		}

		return true;
	}

	/**
	 * Validate the account communications email.
	 *
	 * @param mixed           $value The value being validated.
	 * @param WP_REST_Request $request The request made.
	 * @param string          $param The parameter name, used in error messages.
	 * @return true|WP_Error
	 */
	public function validate_account_communications_email( $value, WP_REST_Request $request, string $param ) {
		$string_validation_result = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $string_validation_result ) {
			return $string_validation_result;
		}

		if ( '' === $value ) {
			return new WP_Error(
				'rest_invalid_pattern',
				__( 'Error: Communications email is required.', 'woocommerce-payments' )
			);
		}

		if ( ! is_email( $value ) ) {
			return new WP_Error(
				'rest_invalid_pattern',
				__( 'Error: Invalid email address: ', 'woocommerce-payments' ) . $value
			);
		}

		return true;
	}

	/**
	 * Retrieve settings.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings(): WP_REST_Response {
		$this->wcpay_gateway->get_form_fields();

		$available_upe_payment_methods = $this->wcpay_gateway->get_upe_available_payment_methods();

		/**
		 * It might be possible that enabled payment methods settings have an invalid state. As an example,
		 * if an account is switched to a new country and earlier country had PM's that are no longer valid; or if the PM is not available anymore.
		 * To keep saving settings working, we are ensuring the enabled payment methods are yet available.
		 */
		$enabled_payment_methods = array_values(
			array_intersect(
				$this->wcpay_gateway->get_upe_enabled_payment_method_ids(),
				$available_upe_payment_methods
			)
		);

		// Gather the status of the Stripe Billing migration for use on the settings page.
		if ( class_exists( 'WC_Subscriptions' ) ) {
			$stripe_billing_migrated_count = $this->wcpay_gateway->get_subscription_migrated_count();

			if ( class_exists( 'WC_Payments_Subscriptions' ) ) {
				$stripe_billing_migrator = WC_Payments_Subscriptions::get_stripe_billing_migrator();

				if ( $stripe_billing_migrator ) {
					$is_migrating_stripe_billing       = $stripe_billing_migrator->is_migrating();
					$stripe_billing_subscription_count = $stripe_billing_migrator->get_stripe_billing_subscription_count();
				}
			}
		}

		return new WP_REST_Response(
			[
				'enabled_payment_method_ids'             => $enabled_payment_methods,
				'available_payment_method_ids'           => $available_upe_payment_methods,
				'payment_method_statuses'                => $this->wcpay_gateway->get_upe_enabled_payment_method_statuses(),
				'duplicated_payment_method_ids'          => $this->wcpay_gateway->find_duplicates(),
				'is_wcpay_enabled'                       => $this->wcpay_gateway->is_enabled(),
				'is_manual_capture_enabled'              => 'yes' === $this->wcpay_gateway->get_option( 'manual_capture' ),
				'is_test_mode_enabled'                   => WC_Payments::mode()->is_test(),
				'is_test_mode_onboarding'                => WC_Payments::mode()->is_test_mode_onboarding(),
				'is_dev_mode_enabled'                    => WC_Payments::mode()->is_dev(),
				'is_multi_currency_enabled'              => WC_Payments_Features::is_customer_multi_currency_enabled(),
				'is_wcpay_subscriptions_enabled'         => WC_Payments_Features::is_wcpay_subscriptions_enabled(),
				'is_stripe_billing_enabled'              => WC_Payments_Features::is_stripe_billing_enabled(),
				'is_wcpay_subscriptions_eligible'        => WC_Payments_Features::is_wcpay_subscriptions_eligible(),
				'is_subscriptions_plugin_active'         => $this->wcpay_gateway->is_subscriptions_plugin_active(),
				'is_woopay_global_theme_support_enabled' => $this->wcpay_gateway->is_woopay_global_theme_support_enabled(),
				'account_country'                        => $this->wcpay_gateway->get_option( 'account_country' ),
				'account_statement_descriptor'           => $this->wcpay_gateway->get_option( 'account_statement_descriptor' ),
				'account_statement_descriptor_kanji'     => $this->wcpay_gateway->get_option( 'account_statement_descriptor_kanji' ),
				'account_statement_descriptor_kana'      => $this->wcpay_gateway->get_option( 'account_statement_descriptor_kana' ),
				'account_business_name'                  => $this->wcpay_gateway->get_option( 'account_business_name' ),
				'account_business_url'                   => $this->wcpay_gateway->get_option( 'account_business_url' ),
				'account_business_support_address'       => $this->wcpay_gateway->get_option( 'account_business_support_address' ),
				'account_business_support_email'         => $this->wcpay_gateway->get_option( 'account_business_support_email' ),
				'account_business_support_phone'         => $this->wcpay_gateway->get_option( 'account_business_support_phone' ),
				'account_branding_logo'                  => $this->wcpay_gateway->get_option( 'account_branding_logo' ),
				'account_branding_icon'                  => $this->wcpay_gateway->get_option( 'account_branding_icon' ),
				'account_branding_primary_color'         => $this->wcpay_gateway->get_option( 'account_branding_primary_color' ),
				'account_branding_secondary_color'       => $this->wcpay_gateway->get_option( 'account_branding_secondary_color' ),
				'account_domestic_currency'              => $this->wcpay_gateway->get_option( 'account_domestic_currency' ),
				'account_communications_email'           => $this->wcpay_gateway->get_option( 'account_communications_email' ),
				'is_payment_request_enabled'             => $this->wcpay_gateway->is_payment_request_enabled(),
				'is_express_checkout_in_payment_methods_enabled' => 'yes' === $this->wcpay_gateway->get_option( 'express_checkout_in_payment_methods' ),
				'is_debug_log_enabled'                   => 'yes' === $this->wcpay_gateway->get_option( 'enable_logging' ),
				'payment_request_button_size'            => $this->wcpay_gateway->get_option( 'payment_request_button_size' ),
				'payment_request_button_type'            => $this->wcpay_gateway->get_option( 'payment_request_button_type' ),
				'payment_request_button_theme'           => $this->wcpay_gateway->get_option( 'payment_request_button_theme' ),
				'payment_request_button_border_radius'   => $this->wcpay_gateway->get_option( 'payment_request_button_border_radius', WC_Payments_Express_Checkout_Button_Handler::DEFAULT_BORDER_RADIUS_IN_PX ),
				'is_saved_cards_enabled'                 => $this->wcpay_gateway->is_saved_cards_enabled(),
				'is_card_present_eligible'               => $this->wcpay_gateway->is_card_present_eligible() && isset( WC()->payment_gateways()->get_available_payment_gateways()['cod'] ),
				'is_woopay_enabled'                      => WC_Payments_Features::is_woopay_eligible() && 'yes' === $this->wcpay_gateway->get_option( 'platform_checkout' ),
				'show_woopay_incompatibility_notice'     => get_option( 'woopay_invalid_extension_found', false ),
				'woopay_custom_message'                  => $this->wcpay_gateway->get_option( 'platform_checkout_custom_message' ),
				'woopay_store_logo'                      => $this->wcpay_gateway->get_option( 'platform_checkout_store_logo' ),
				'deposit_schedule_interval'              => $this->wcpay_gateway->get_option( 'deposit_schedule_interval' ),
				'deposit_schedule_monthly_anchor'        => $this->wcpay_gateway->get_option( 'deposit_schedule_monthly_anchor' ),
				'deposit_schedule_weekly_anchor'         => $this->wcpay_gateway->get_option( 'deposit_schedule_weekly_anchor' ),
				'deposit_delay_days'                     => $this->wcpay_gateway->get_option( 'deposit_delay_days' ),
				'deposit_status'                         => $this->wcpay_gateway->get_option( 'deposit_status' ),
				'deposit_restrictions'                   => $this->wcpay_gateway->get_option( 'deposit_restrictions' ),
				'deposit_completed_waiting_period'       => $this->wcpay_gateway->get_option( 'deposit_completed_waiting_period' ),
				'current_protection_level'               => $this->wcpay_gateway->get_option( 'current_protection_level' ),
				'advanced_fraud_protection_settings'     => $this->wcpay_gateway->get_option( 'advanced_fraud_protection_settings' ),
				'fraud_prevention_proxy_support'         => 'yes' === $this->wcpay_gateway->get_option( 'fraud_prevention_proxy_support', 'yes' ),
				'is_migrating_stripe_billing'            => $is_migrating_stripe_billing ?? false,
				'stripe_billing_subscription_count'      => $stripe_billing_subscription_count ?? 0,
				'stripe_billing_migrated_count'          => $stripe_billing_migrated_count ?? 0,
				'express_checkout_product_methods'       => $this->wcpay_gateway->get_option( 'express_checkout_product_methods', [] ),
				'express_checkout_cart_methods'          => $this->wcpay_gateway->get_option( 'express_checkout_cart_methods', [] ),
				'express_checkout_checkout_methods'      => $this->wcpay_gateway->get_option( 'express_checkout_checkout_methods', [] ),
			]
		);
	}

	/**
	 * Update settings.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 */
	public function update_settings( WP_REST_Request $request ) {
		$paired_validation = $this->validate_manual_capture_and_stripe_billing( $request );
		if ( is_wp_error( $paired_validation ) ) {
			return $paired_validation;
		}

		$fraud_protection_update = $this->resolve_fraud_protection_update( $request );
		if ( is_wp_error( $fraud_protection_update ) ) {
			return $fraud_protection_update;
		}

		// Save fraud rules to the server before writing local options so a failed server request
		// cannot leave manual capture, Stripe Billing, or other local settings half-updated.
		if ( null !== $fraud_protection_update ) {
			$fraud_save_result = $this->update_fraud_protection_settings( $fraud_protection_update['level'], $fraud_protection_update['ruleset'] );
			if ( is_wp_error( $fraud_save_result ) ) {
				return $fraud_save_result;
			}
		}

		$this->update_is_wcpay_enabled( $request );
		$this->update_enabled_payment_methods( $request );
		$this->update_is_manual_capture_enabled( $request );
		$this->update_is_stripe_billing_enabled( $request );
		$this->update_is_test_mode_enabled( $request );
		$this->update_is_debug_log_enabled( $request );
		$this->update_is_multi_currency_enabled( $request );
		$this->update_is_wcpay_subscriptions_enabled( $request );
		$this->update_is_payment_request_enabled( $request );
		$this->update_is_express_checkout_in_payment_methods_enabled( $request );
		$this->update_payment_request_appearance( $request );
		$this->update_is_saved_cards_enabled( $request );
		$this->update_is_woopay_enabled( $request );
		$this->update_is_woopay_global_theme_support_enabled( $request );
		$this->update_woopay_store_logo( $request );
		$this->update_woopay_custom_message( $request );
		$this->track_woopay_enabled_locations( $request );
		$this->update_express_checkout_location_methods( $request );
		$this->update_fraud_prevention_proxy_support( $request );

		$update_account_result = $this->update_account( $request );

		if ( is_wp_error( $update_account_result ) ) {
			return $this->build_server_error_response( $update_account_result );
		}

		// Sync the store setup with the Transact Platform.
		$this->account->store_setup_sync();

		return new WP_REST_Response( $this->get_settings(), 200 );
	}

	/**
	 * Schedule a migration of Stripe Billing subscriptions.
	 *
	 * @param WP_REST_Request|null $request The request object. Optional. If passed, the function will return a REST response.
	 *
	 * @return WP_REST_Response|null The response object, if this is a REST request.
	 */
	public function schedule_stripe_billing_migration( ?WP_REST_Request $request = null ) {

		if ( class_exists( 'WC_Payments_Subscriptions' ) ) {
			$stripe_billing_migrator = WC_Payments_Subscriptions::get_stripe_billing_migrator();

			if ( $stripe_billing_migrator && ! $stripe_billing_migrator->is_migrating() && $stripe_billing_migrator->get_stripe_billing_subscription_count() > 0 ) {
				$stripe_billing_migrator->schedule_migrate_wcpay_subscriptions_action();
			}
		}

		// Return a response if this is a REST request.
		if ( $request ) {
			return new WP_REST_Response( [], 200 );
		}

		return null;
	}

	/**
	 * Updates WooPayments enabled status.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_wcpay_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_wcpay_enabled' ) ) {
			return;
		}

		$is_wcpay_enabled = $request->get_param( 'is_wcpay_enabled' );

		if ( $is_wcpay_enabled ) {
			$this->wcpay_gateway->enable();
		} else {
			$this->wcpay_gateway->disable();
		}
	}

	/**
	 * Updates the list of enabled payment methods.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_enabled_payment_methods( WP_REST_Request $request ) {
		$has_enabled_methods      = $request->has_param( 'enabled_payment_method_ids' );
		$is_manual_capture_active = $request->has_param( 'is_manual_capture_enabled' )
			? (bool) $request->get_param( 'is_manual_capture_enabled' )
			: 'yes' === $this->wcpay_gateway->get_option( 'manual_capture' );

		if ( ! $has_enabled_methods ) {
			if ( ! $request->has_param( 'is_manual_capture_enabled' ) || ! $is_manual_capture_active ) {
				return;
			}
			$active_payment_methods       = $this->wcpay_gateway->get_upe_enabled_payment_method_ids();
			$payment_method_ids_to_enable = $this->filter_manual_capture_payment_methods( $active_payment_methods );
			if ( $payment_method_ids_to_enable === $active_payment_methods ) {
				return;
			}
		} else {
			$payment_method_ids_to_enable = $request->get_param( 'enabled_payment_method_ids' );
			if ( $is_manual_capture_active ) {
				$payment_method_ids_to_enable = $this->filter_manual_capture_payment_methods( $payment_method_ids_to_enable );
			}

			$available_payment_methods = $this->wcpay_gateway->get_upe_available_payment_methods();

			$payment_method_ids_to_enable = array_values(
				array_filter(
					$payment_method_ids_to_enable,
					function ( $payment_method ) use ( $available_payment_methods ) {
						return in_array( $payment_method, $available_payment_methods, true );
					}
				)
			);

			// The list is now restricted to available methods, i.e. those the account has fees for
			// (see get_upe_available_payment_methods). So the capability request below is already
			// scoped to fee-backed methods and doesn't need to re-check fees itself.
			$this->request_unrequested_payment_methods( $payment_method_ids_to_enable );
		}

		$active_payment_methods   = $this->wcpay_gateway->get_upe_enabled_payment_method_ids();
		$disabled_payment_methods = array_diff( $active_payment_methods, $payment_method_ids_to_enable );
		$enabled_payment_methods  = array_diff( $payment_method_ids_to_enable, $active_payment_methods );

		// Log Tracks events for each enabled/disabled payment method.
		// We log these events before actually enabling/disabling the payment methods
		// to ensure that if enabling/disabling fails, we still have a record of the
		// attempt.
		$pm_to_capability_key_map = $this->wcpay_gateway->get_payment_method_capability_key_map();
		foreach ( $disabled_payment_methods as $disabled_payment_method ) {
			$this->tracks_event(
				Track_Events::PAYMENT_METHOD_DISABLED,
				[
					'payment_method_id' => $disabled_payment_method,
					'capability_id'     => $pm_to_capability_key_map[ $disabled_payment_method ] ?? null,
				]
			);
		}
		foreach ( $enabled_payment_methods as $enabled_payment_method ) {
			$this->tracks_event(
				Track_Events::PAYMENT_METHOD_ENABLED,
				[
					'payment_method_id' => $enabled_payment_method,
					'capability_id'     => $pm_to_capability_key_map[ $enabled_payment_method ] ?? null,
				]
			);
		}

		foreach ( $enabled_payment_methods as $payment_method_id ) {
			$gateway = WC_Payments::get_payment_gateway_by_id( $payment_method_id );
			if ( ! $gateway ) {
				/* translators: 1: Payment method ID, 2: Error message */
				WC_Payments_Utils::log_to_wc( sprintf( 'Failed to enable payment method %1$s: %2$s', $payment_method_id, 'payment gateway instance not available' ), 'warning' );
				continue;
			}

			// Try to activate any promotions for this payment method BEFORE enabling it.
			// This is done first because visible promotions are filtered out for already-enabled PMs.
			// The service method handles its own exception catching, logging, and tracking internally.
			$this->pm_promotions_service->maybe_activate_promotion_for_payment_method( $payment_method_id );

			$gateway->enable();
		}

		foreach ( $disabled_payment_methods as $payment_method_id ) {
			$gateway = WC_Payments::get_payment_gateway_by_id( $payment_method_id );
			if ( ! $gateway ) {
				/* translators: 1: Payment method ID, 2: Error message */
				WC_Payments_Utils::log_to_wc( sprintf( 'Failed to disable payment method %1$s: %2$s', $payment_method_id, 'payment gateway instance not available' ), 'warning' );
				continue;
			}
			$gateway->disable();
		}

		// Keep the enabled payment method IDs list synchronized across gateway setting objects unless we remove this list with all dependencies.
		foreach ( WC_Payments::get_payment_gateway_map() as $payment_gateway ) {
			$payment_gateway->update_option( 'upe_enabled_payment_method_ids', $payment_method_ids_to_enable );
		}
	}

	/**
	 * Requests the capabilities of unrequested payment methods
	 *
	 * @param   array $payment_method_ids_to_enable  Enabled Payment method ID's.
	 *
	 * @return  void
	 */
	private function request_unrequested_payment_methods( $payment_method_ids_to_enable ) {
		$capability_key_map      = $this->wcpay_gateway->get_payment_method_capability_key_map();
		$payment_method_statuses = $this->wcpay_gateway->get_upe_enabled_payment_method_statuses();
		$cache_needs_refresh     = false;
		foreach ( $payment_method_ids_to_enable as $payment_method_id_to_enable ) {
			$stripe_key = $capability_key_map[ $payment_method_id_to_enable ] ?? null;
			if ( null === $stripe_key ) {
				continue;
			}

			// A never-requested capability is absent from the cached account data rather than
			// reported as 'unrequested' — and the settings UI treats that absence as 'unrequested',
			// letting the merchant enable the method. Default the same way so it gets requested here.
			if ( 'unrequested' === ( $payment_method_statuses[ $stripe_key ]['status'] ?? 'unrequested' ) ) {
				$request = Request_Account_Capability::create();
				$request->set_capability_id( $stripe_key );
				$request->set_requested( true );
				$request_result      = $request->send();
				$cache_needs_refresh = $cache_needs_refresh || 'unrequested' !== $request_result['status'];
			}
		}

		if ( $cache_needs_refresh ) {
			$this->wcpay_gateway->refresh_cached_account_data();
		}
	}

	/**
	 * Updates WooPayments manual capture.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_manual_capture_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_manual_capture_enabled' ) ) {
			return;
		}

		$is_manual_capture_enabled = $request->get_param( 'is_manual_capture_enabled' );

		$this->wcpay_gateway->update_option( 'manual_capture', $is_manual_capture_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates WooPayments test mode.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_test_mode_enabled( WP_REST_Request $request ) {
		// Avoid updating test mode when dev mode or test mode onboarding is enabled.
		if ( WC_Payments::mode()->is_dev() || WC_Payments::mode()->is_test_mode_onboarding() ) {
			return;
		}

		if ( ! $request->has_param( 'is_test_mode_enabled' ) ) {
			return;
		}

		$is_test_mode_enabled = (bool) $request->get_param( 'is_test_mode_enabled' );

		$this->wcpay_gateway->update_option( 'test_mode', $is_test_mode_enabled ? 'yes' : 'no' );

		// Refresh the cached Mode singleton so get_settings() in this same request returns the effective mode.
		$effective_test_mode = (bool) apply_filters( 'wcpay_test_mode', $is_test_mode_enabled ); // phpcs:ignore WooCommerce.Commenting.CommentHooks
		if ( $effective_test_mode ) {
			WC_Payments::mode()->test();
		} else {
			WC_Payments::mode()->live();
		}
	}

	/**
	 * Updates WooPayments test mode.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_debug_log_enabled( WP_REST_Request $request ) {
		// Avoid updating test mode when dev mode is enabled.
		if ( WC_Payments::mode()->is_dev() ) {
			return;
		}

		if ( ! $request->has_param( 'is_debug_log_enabled' ) ) {
			return;
		}

		$is_debug_log_enabled = $request->get_param( 'is_debug_log_enabled' );

		$this->wcpay_gateway->update_option( 'enable_logging', $is_debug_log_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates customer Multi-Currency feature status.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_multi_currency_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_multi_currency_enabled' ) ) {
			return;
		}

		$is_multi_currency_enabled = $request->get_param( 'is_multi_currency_enabled' );

		update_option( '_wcpay_feature_customer_multi_currency', $is_multi_currency_enabled ? '1' : '0' );
	}

	/**
	 * Updates the WCPay Subscriptions feature status.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_wcpay_subscriptions_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_wcpay_subscriptions_enabled' ) ) {
			return;
		}

		$is_wcpay_subscriptions_enabled = $request->get_param( 'is_wcpay_subscriptions_enabled' );

		// Prevent enabling bundled subscriptions - feature has been removed in 10.2.0.
		// Only allow disabling the feature if it was previously enabled.
		if ( ! $is_wcpay_subscriptions_enabled ) {
			update_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '0' );
		}
	}

	/**
	 * Updates WooPayments account fields
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_account( WP_REST_Request $request ) {
		$updated_fields_callback = function ( $value, string $key ) {
			return array_key_exists( $key, WC_Payment_Gateway_WCPay::ACCOUNT_SETTINGS_MAPPING ) &&
				$this->wcpay_gateway->get_option( $key ) !== $value;
		};
		// Filter out fields that are unchanged or not in the list of fields to update.
		$updated_fields = array_filter( $request->get_params(), $updated_fields_callback, ARRAY_FILTER_USE_BOTH );

		// If we are updating an anchor for the deposit schedule then we must also send through the interval.
		if ( ! isset( $updated_fields['deposit_schedule_interval'] ) && array_intersect( array_keys( $updated_fields ), [ 'deposit_schedule_monthly_anchor', 'deposit_schedule_weekly_anchor' ] ) ) {
			$updated_fields['deposit_schedule_interval'] = $this->wcpay_gateway->get_option( 'deposit_schedule_interval' );
		}

		// If we are updating any deposit schedule values, we should invalidate the next deposit notice dismissed notice option.
		if ( preg_grep( '/^deposit_schedule_/', array_keys( $updated_fields ) ) ) {
			delete_option( 'wcpay_next_deposit_notice_dismissed' );
		}

		$result = $this->wcpay_gateway->update_account_settings( $updated_fields );

		if ( is_wp_error( $result ) || empty( $result ) || ! is_array( $result ) ) {
			return $result;
		}

		foreach ( $result as $account_key => $value ) {
			$this->wcpay_gateway->update_cached_account_data( $account_key, $value );
		}

		if ( array_key_exists( 'statement_descriptor', $result ) ) {
			delete_option( \WCPay\Internal\Service\DisputeReadinessService::STATEMENT_DESCRIPTOR_CONFIRMATION_OPTION );
		}

		return $result;
	}

	/**
	 * Build the REST response for a server-side account update failure.
	 *
	 * When the server error identifies a specific request field that maps to one of our
	 * settings fields, the response mirrors the WP REST `rest_invalid_param` envelope so the
	 * settings UI can render the message inline next to the field. Otherwise, the legacy
	 * `server_error` shape is returned and the message is shown as a generic notice.
	 *
	 * @param WP_Error $error The error returned by update_account.
	 *
	 * @return WP_REST_Response
	 */
	private function build_server_error_response( WP_Error $error ): WP_REST_Response {
		$message     = $error->get_error_message();
		$error_code  = $error->get_error_code();
		$error_data  = $error->get_error_data();
		$setting_key = isset( $error_data['param'] )
			? $this->map_error_param_to_setting_key( $error_data['param'] )
			: null;

		if ( null === $setting_key ) {
			return new WP_REST_Response( [ 'server_error' => $message ], 400 );
		}

		return new WP_REST_Response(
			[
				'code'    => 'wcpay_server_error',
				/* translators: %s: setting field key, e.g. account_business_support_phone */
				'message' => sprintf( __( 'Invalid parameter(s): %s', 'woocommerce-payments' ), $setting_key ),
				'data'    => [
					'status'  => 400,
					'params'  => [ $setting_key => $message ],
					'details' => [
						$setting_key => [
							'code'    => $error_code,
							'message' => $message,
							'data'    => null,
						],
					],
				],
			],
			400
		);
	}

	/**
	 * Map a server error `param` to the corresponding WooPayments setting key.
	 *
	 * The server identifies the offending field using the same account field names this
	 * client sends in the settings update request — the values of
	 * {@see WC_Payment_Gateway_WCPay::ACCOUNT_SETTINGS_MAPPING} — so an exact reverse
	 * lookup resolves it. Only fields the client renders inline
	 * ({@see self::INLINE_ERROR_SETTING_KEYS}) are returned — for any other field the
	 * inline envelope would suppress the notice without anything rendering the message,
	 * and it would be lost.
	 *
	 * @param string|null $param Field name from the server error response.
	 *
	 * @return string|null Matching setting key, or null if no mapping is found.
	 */
	private function map_error_param_to_setting_key( ?string $param ): ?string {
		if ( null === $param || '' === $param ) {
			return null;
		}

		$setting_key = array_search( $param, WC_Payment_Gateway_WCPay::ACCOUNT_SETTINGS_MAPPING, true );

		if ( false === $setting_key || ! in_array( $setting_key, self::INLINE_ERROR_SETTING_KEYS, true ) ) {
			return null;
		}

		return $setting_key;
	}

	/**
	 * Updates the "payment request" enable/disable settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_payment_request_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_payment_request_enabled' ) ) {
			return;
		}

		$is_payment_request_enabled = $request->get_param( 'is_payment_request_enabled' );

		// Update Google Pay and Apple Pay enabled settings to keep them in sync.
		$google_pay_gateway = WC_Payments::get_payment_gateway_by_id( \WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::get_id() );
		$apple_pay_gateway  = WC_Payments::get_payment_gateway_by_id( \WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition::get_id() );
		if ( $is_payment_request_enabled ) {
			if ( $google_pay_gateway ) {
				$google_pay_gateway->enable();
			}
			if ( $apple_pay_gateway ) {
				$apple_pay_gateway->enable();
			}
		} else {
			if ( $google_pay_gateway ) {
				$google_pay_gateway->disable();
			}
			if ( $apple_pay_gateway ) {
				$apple_pay_gateway->disable();
			}
		}
	}

	/**
	 * Updates the "express checkout in payment methods" enable/disable settings.
	 * This controls whether Apple Pay, Google Pay, and Amazon Pay appear as options
	 * in the payment methods list instead of as separate express checkout buttons.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_express_checkout_in_payment_methods_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_express_checkout_in_payment_methods_enabled' ) ) {
			return;
		}

		$is_express_checkout_in_payment_methods_enabled = $request->get_param( 'is_express_checkout_in_payment_methods_enabled' );

		$this->wcpay_gateway->update_option( 'express_checkout_in_payment_methods', $is_express_checkout_in_payment_methods_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates appearance attributes of the payment request button.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_payment_request_appearance( WP_REST_Request $request ) {
		$attributes = [
			'payment_request_button_type'          => 'payment_request_button_type',
			'payment_request_button_size'          => 'payment_request_button_size',
			'payment_request_button_theme'         => 'payment_request_button_theme',
			'payment_request_button_border_radius' => 'payment_request_button_border_radius',
		];
		foreach ( $attributes as $request_key => $attribute ) {
			if ( ! $request->has_param( $request_key ) ) {
				continue;
			}

			$value = $request->get_param( $request_key );
			$this->wcpay_gateway->update_option( $attribute, $value );
		}
	}

	/**
	 * Updates WooPayments "saved cards" feature.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_saved_cards_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_saved_cards_enabled' ) ) {
			return;
		}

		$is_saved_cards_enabled = $request->get_param( 'is_saved_cards_enabled' );

		$this->wcpay_gateway->update_option( 'saved_cards', $is_saved_cards_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates the "woopay" enable/disable settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_woopay_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_woopay_enabled' ) ) {
			return;
		}

		$is_woopay_enabled = $request->get_param( 'is_woopay_enabled' );

		$this->wcpay_gateway->update_is_woopay_enabled( $is_woopay_enabled );
	}

	/**
	 * Updates the WooPay Global Theme Support enable/disable settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_woopay_global_theme_support_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_woopay_global_theme_support_enabled' ) ) {
			return;
		}

		$value = $request->get_param( 'is_woopay_global_theme_support_enabled' );

		$this->wcpay_gateway->update_is_woopay_global_theme_support_enabled( $value );
	}

	/**
	 * Updates the custom message that will appear for woopay customers.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_woopay_custom_message( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'woopay_custom_message' ) ) {
			return;
		}

		$woopay_custom_message = $request->get_param( 'woopay_custom_message' );
		$woopay_custom_message = str_replace( '[terms_of_service_link]', '[terms]', $woopay_custom_message );
		$woopay_custom_message = str_replace( '[privacy_policy_link]', '[privacy_policy]', $woopay_custom_message );

		$this->wcpay_gateway->update_option( 'platform_checkout_custom_message', $woopay_custom_message );
	}

	/**
	 * Updates the store logo that will appear for woopay customers.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_woopay_store_logo( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'woopay_store_logo' ) ) {
			return;
		}

		$woopay_store_logo = $request->get_param( 'woopay_store_logo' );

		$this->wcpay_gateway->update_option( 'platform_checkout_store_logo', $woopay_store_logo );
	}

	/**
	 * Tracks changes to WooPay enabled locations for analytics.
	 *
	 * Derives the WooPay locations from the new location-centric express checkout settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function track_woopay_enabled_locations( WP_REST_Request $request ) {
		$is_woopay_enabled = WC_Payments_Features::is_woopay_enabled();
		if ( ! $is_woopay_enabled ) {
			return;
		}

		$locations          = [ 'product', 'cart', 'checkout' ];
		$has_location_param = false;

		foreach ( $locations as $location ) {
			if ( $request->has_param( "express_checkout_{$location}_methods" ) ) {
				$has_location_param = true;
				break;
			}
		}

		if ( ! $has_location_param ) {
			return;
		}

		// Build the list of locations where WooPay is enabled.
		$woopay_enabled_locations = [];
		foreach ( $locations as $location ) {
			$param_name = "express_checkout_{$location}_methods";
			if ( $request->has_param( $param_name ) ) {
				$methods = $request->get_param( $param_name );
				if ( is_array( $methods ) && in_array( 'woopay', $methods, true ) ) {
					$woopay_enabled_locations[] = $location;
				}
			} else {
				// Fall back to current saved setting if not in request.
				$methods = $this->wcpay_gateway->get_option( $param_name, [] );
				if ( is_array( $methods ) && in_array( 'woopay', $methods, true ) ) {
					$woopay_enabled_locations[] = $location;
				}
			}
		}

		// All possible locations for tracking comparison.
		$all_locations = array_combine( $locations, $locations );

		WC_Payments::woopay_tracker()->woopay_locations_updated( $all_locations, $woopay_enabled_locations );
	}

	/**
	 * Updates the express checkout methods enabled at each location.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_express_checkout_location_methods( WP_REST_Request $request ) {
		$locations = [ 'product', 'cart', 'checkout' ];

		foreach ( $locations as $location ) {
			$param_name = "express_checkout_{$location}_methods";

			if ( ! $request->has_param( $param_name ) ) {
				continue;
			}

			$methods = $request->get_param( $param_name );
			$this->wcpay_gateway->update_option( $param_name, $methods );
		}
	}

	/**
	 * Filters a list of payment method IDs down to those that support manual capture.
	 *
	 * @param array $payment_method_ids Payment method IDs to filter.
	 * @return array
	 */
	private function filter_manual_capture_payment_methods( array $payment_method_ids ): array {
		$registry        = PaymentMethodDefinitionRegistry::instance();
		$all_definitions = $registry->get_all_payment_method_definitions();

		return array_values(
			array_filter(
				$payment_method_ids,
				static function ( $payment_method_id ) use ( $all_definitions ) {
					// Always allow Link since it follows the card's capture behavior.
					if ( Payment_Method::LINK === $payment_method_id ) {
						return true;
					}
					if ( isset( $all_definitions[ $payment_method_id ] ) ) {
						return PaymentMethodUtils::allows_manual_capture( $all_definitions[ $payment_method_id ] );
					}
					return false;
				}
			)
		);
	}

	/**
	 * Rejects enabling manual capture and Stripe Billing together, evaluated on the resulting state.
	 *
	 * Only blocks when a changed value creates the conflict so stores already in that state can still
	 * save unrelated settings or turn either option off.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return true|WP_Error
	 */
	private function validate_manual_capture_and_stripe_billing( WP_REST_Request $request ) {
		$stored_manual_capture = 'yes' === $this->wcpay_gateway->get_option( 'manual_capture' );
		$stored_stripe_billing = WC_Payments_Features::is_stripe_billing_enabled();
		$manual_capture        = $request->has_param( 'is_manual_capture_enabled' ) ? (bool) $request->get_param( 'is_manual_capture_enabled' ) : $stored_manual_capture;
		$stripe_billing        = $request->has_param( 'is_stripe_billing_enabled' ) ? (bool) $request->get_param( 'is_stripe_billing_enabled' ) : $stored_stripe_billing;

		if ( $manual_capture && $stripe_billing && ! ( $stored_manual_capture && $stored_stripe_billing ) ) {
			return new WP_Error(
				'wcpay_manual_capture_stripe_billing_conflict',
				__( 'Manual capture cannot be enabled while Stripe Billing is enabled.', 'woocommerce-payments' ),
				[ 'status' => 400 ]
			);
		}

		return true;
	}

	/**
	 * Resolves and validates a fraud protection update before any setting is written.
	 *
	 * Handles both full-settings saves and partial updates that send only the protection level or
	 * only the advanced ruleset.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return array{level: string, ruleset: array}|WP_Error|null Null when no fraud update is needed.
	 */
	private function resolve_fraud_protection_update( WP_REST_Request $request ) {
		$has_level = $request->has_param( 'current_protection_level' );
		$has_rules = $request->has_param( 'advanced_fraud_protection_settings' );
		if ( ! $has_level && ! $has_rules ) {
			return null;
		}

		$valid_levels = [ 'basic', 'standard', 'high', 'advanced' ];
		if ( $has_level ) {
			$protection_level = $request->get_param( 'current_protection_level' );
			if ( ! in_array( $protection_level, $valid_levels, true ) ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'Invalid fraud protection level.', 'woocommerce-payments' ),
					[ 'status' => 400 ]
				);
			}
		}

		$stored_level = (string) $this->wcpay_gateway->get_option( 'current_protection_level' );
		if ( ! $has_level ) {
			$protection_level = $stored_level;
			if ( ! in_array( $protection_level, $valid_levels, true ) ) {
				return null;
			}
		}

		if ( 'advanced' !== $protection_level ) {
			if ( ! $has_level ) {
				return new WP_Error(
					'wcpay_invalid_fraud_protection_update',
					__( 'Advanced fraud protection rules require the advanced protection level.', 'woocommerce-payments' ),
					[ 'status' => 400 ]
				);
			}

			// Classic settings echoes fallback level + 'error' when the fraud fetch failed and its fieldset is disabled.
			if ( $has_rules && 'error' === $request->get_param( 'advanced_fraud_protection_settings' ) ) {
				return null;
			}

			switch ( $protection_level ) {
				case 'basic':
					$ruleset_config = Fraud_Risk_Tools::get_basic_protection_settings();
					break;
				case 'standard':
					$ruleset_config = Fraud_Risk_Tools::get_standard_protection_settings();
					break;
				case 'high':
					$ruleset_config = Fraud_Risk_Tools::get_high_protection_settings();
					break;
			}

			if ( $protection_level === $stored_level && $ruleset_config === $this->wcpay_gateway->get_option( 'advanced_fraud_protection_settings' ) ) {
				return null;
			}

			return [
				'level'   => $protection_level,
				'ruleset' => $ruleset_config,
			];
		}

		if ( ! $has_rules ) {
			if ( 'advanced' === $stored_level ) {
				return null;
			}

			$stored_ruleset = $this->wcpay_gateway->get_option( 'advanced_fraud_protection_settings' );
			if ( is_array( $stored_ruleset ) && ! empty( $stored_ruleset ) && Fraud_Risk_Tools::is_valid_ruleset_array( $stored_ruleset ) ) {
				return [
					'level'   => 'advanced',
					'ruleset' => $stored_ruleset,
				];
			}

			return new WP_Error(
				'wcpay_invalid_fraud_ruleset',
				__( 'At least one risk filter needs to be enabled for advanced protection.', 'woocommerce-payments' ),
				[ 'status' => 400 ]
			);
		}

		$received_ruleset = $request->get_param( 'advanced_fraud_protection_settings' );
		if ( 'advanced' === $stored_level && ( 'error' === $received_ruleset || $received_ruleset === $this->wcpay_gateway->get_option( 'advanced_fraud_protection_settings' ) ) ) {
			return null;
		}

		if ( is_array( $received_ruleset ) && empty( $received_ruleset ) ) {
			return new WP_Error(
				'wcpay_invalid_fraud_ruleset',
				__( 'At least one risk filter needs to be enabled for advanced protection.', 'woocommerce-payments' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! is_array( $received_ruleset ) || ! Fraud_Risk_Tools::is_valid_ruleset_array( $received_ruleset ) ) {
			return new WP_Error(
				'wcpay_invalid_fraud_ruleset',
				__( 'Invalid ruleset configuration.', 'woocommerce-payments' ),
				[ 'status' => 400 ]
			);
		}

		return [
			'level'   => 'advanced',
			'ruleset' => $received_ruleset,
		];
	}

	/**
	 * Updates the settings of fraud protection rules (both settings and level in one function, because they are connected).
	 *
	 * @param string $protection_level Validated protection level.
	 * @param array  $ruleset_config   Validated ruleset configuration.
	 *
	 * @return WP_Error|null Error when saving the ruleset to the server fails.
	 */
	private function update_fraud_protection_settings( string $protection_level, array $ruleset_config ) {
		// Save ruleset to the server.
		try {
			$this->api_client->save_fraud_ruleset( $ruleset_config );
		} catch ( Exception $exception ) {
			Logger::error( 'Failed to save fraud protection settings: ' . $exception->getMessage() );
			$status = ( $exception instanceof API_Exception && $exception->get_http_code() >= 400 ) ? $exception->get_http_code() : 500;
			return new WP_Error(
				'wcpay_fraud_ruleset_save_failed',
				__( 'Unable to save fraud protection settings. Please try again.', 'woocommerce-payments' ),
				[ 'status' => $status ]
			);
		}

		// Update local cache.
		$this->wcpay_gateway->update_cached_account_data(
			'fraud_mitigation_settings',
			[ 'avs_check_enabled' => $this->get_avs_check_enabled( $ruleset_config ) ]
		);
		delete_transient( 'wcpay_fraud_protection_settings' );
		set_transient( 'wcpay_fraud_protection_settings', $ruleset_config, 1 * DAY_IN_SECONDS );

		// Update the option only when server update succeeds.
		update_option( 'current_protection_level', $protection_level );

		return null;
	}

	/**
	 * Persists the "Shopper IP source" setting.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_fraud_prevention_proxy_support( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'fraud_prevention_proxy_support' ) ) {
			return;
		}

		$this->wcpay_gateway->update_option(
			'fraud_prevention_proxy_support',
			$request->get_param( 'fraud_prevention_proxy_support' ) ? 'yes' : 'no'
		);
	}

	/**
	 * Updates the Stripe Billing Subscriptions feature status.
	 *
	 * @param WP_REST_Request $request Request object.
	 */
	private function update_is_stripe_billing_enabled( WP_REST_Request $request ) {
		if ( ! $request->has_param( 'is_stripe_billing_enabled' ) ) {
			return;
		}

		$is_stripe_billing_enabled = $request->get_param( 'is_stripe_billing_enabled' );

		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, $is_stripe_billing_enabled ? '1' : '0' );

		// Schedule a migration if Stripe Billing was disabled and there are subscriptions to migrate.
		if ( ! $is_stripe_billing_enabled ) {
			$this->schedule_stripe_billing_migration();
		}
	}

	/**
	 * Get the AVS check enabled status from the ruleset config.
	 *
	 * @param array $ruleset_config The ruleset config.
	 *
	 * @return bool
	 */
	private function get_avs_check_enabled( array $ruleset_config ) {
		$avs_check_enabled = false;

		foreach ( $ruleset_config as $rule_definition ) {
			if ( 'avs_verification' === $rule_definition['key'] ) {
				$avs_check_enabled = true;
				break;
			}
		}

		return $avs_check_enabled;
	}

	/**
	 * Send a Tracks event.
	 *
	 * By default Woo adds `url`, `blog_lang`, `blog_id`, `store_id`, `products_count`, and `wc_version`
	 * properties to every event.
	 *
	 * @todo This is a duplicate of the one in the WC_Payments_Account and WC_Payments_Onboarding_Service classes.
	 *
	 * @param string $name       The event name.
	 * @param array  $properties Optional. The event custom properties.
	 *
	 * @return void
	 */
	private function tracks_event( string $name, array $properties = [] ) {
		if ( ! function_exists( 'wc_admin_record_tracks_event' ) ) {
			return;
		}

		// Add default properties to every event.
		$account_service = WC_Payments::get_account_service();
		$tracking_info   = $account_service ? $account_service->get_tracking_info() : [];

		$properties = array_merge(
			$properties,
			[
				'is_test_mode'      => WC_Payments::mode()->is_test(),
				'jetpack_connected' => $this->api_client->is_server_connected(),
				'wcpay_version'     => WCPAY_VERSION_NUMBER,
				'woo_country_code'  => WC()->countries->get_base_country(),
			],
			$tracking_info ?? []
		);

		wc_admin_record_tracks_event( $name, $properties );

		Logger::info( 'Tracks event: ' . $name . ' with data: ' . wp_json_encode( WC_Payments_Utils::redact_array( $properties, [ 'woo_country_code' ] ) ) );
	}
}
