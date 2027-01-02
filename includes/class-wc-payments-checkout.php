<?php
/**
 * Class WC_Payments_Checkout
 *
 * @package WooCommerce\Payments
 */

namespace WCPay;

use Exception;
use Jetpack_Options;
use WC_AJAX;
use WC_Checkout;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Customer_Service;
use WC_Payments_Fraud_Service;
use WC_Payments_Styles_Cache;
use WC_Payments_Utils;
use WC_Payments_Features;
use WCPay\Constants\Payment_Method;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;
use WC_Payment_Gateway_WCPay;
use WCPay\Internal\PluginManagement\AssetLocator;
use WCPay\WooPay\WooPay_Utilities;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\WooPay\WooPay_Session;

/**
 * WC_Payments_Checkout
 */
class WC_Payments_Checkout {

	/**
	 * ID of the checkout element that carries the billing field settings between checkout updates.
	 */
	private const BILLING_FIELDS_CONFIG_ID = 'wcpay-billing-fields-config';

	/**
	 * WC Payments Gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	protected $gateway;

	/**
	 * WooPay Utilities.
	 *
	 * @var WooPay_Utilities
	 */
	protected $woopay_util;

	/**
	 * WC Payments Account.
	 *
	 * @var WC_Payments_Account
	 */
	protected $account;

	/**
	 * WC Payments Customer Service
	 *
	 * @var WC_Payments_Customer_Service
	 */
	protected $customer_service;

	/**
	 * WC_Payments_Fraud_Service instance to get information about fraud services.
	 *
	 * @var WC_Payments_Fraud_Service
	 */
	protected $fraud_service;

	/**
	 * Construct.
	 *
	 * @param WC_Payment_Gateway_WCPay     $gateway          WC Payment Gateway.
	 * @param WooPay_Utilities             $woopay_util      WooPay Utilities.
	 * @param WC_Payments_Account          $account          WC Payments Account.
	 * @param WC_Payments_Customer_Service $customer_service WC Payments Customer Service.
	 * @param WC_Payments_Fraud_Service    $fraud_service    Fraud service instance.
	 */
	public function __construct(
		WC_Payment_Gateway_WCPay $gateway,
		WooPay_Utilities $woopay_util,
		WC_Payments_Account $account,
		WC_Payments_Customer_Service $customer_service,
		WC_Payments_Fraud_Service $fraud_service
	) {
		$this->gateway          = $gateway;
		$this->woopay_util      = $woopay_util;
		$this->account          = $account;
		$this->customer_service = $customer_service;
		$this->fraud_service    = $fraud_service;
	}

	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wc_payments_set_gateway', [ $this, 'set_gateway' ] );
		add_action( 'wc_payments_add_upe_payment_fields', [ $this, 'payment_fields' ] );
		add_action( 'wp', [ $this->gateway, 'maybe_process_upe_redirect' ] );

		add_action( 'wp_enqueue_scripts', [ $this, 'register_scripts' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'register_scripts_for_zero_order_total' ], 11 );
		// Hooked to wp_footer (like the Stripe gateway) rather than wp_enqueue_scripts on purpose:
		// on a normal pay-for-order page payment_fields() enqueues during the body render, so by
		// wp_footer the script is already enqueued and this loader no-ops — letting payment_fields()
		// own the full setup (CSS, wcpayCustomerData, action hooks). It only acts when the form was
		// not rendered (the guest verification interstitial). Priority stays below wp_print_footer_scripts (20).
		add_action( 'wp_footer', [ $this, 'maybe_load_pay_for_order_scripts' ] );
		add_action( 'woocommerce_after_checkout_form', [ $this, 'maybe_load_checkout_scripts' ] );
		add_action( 'woocommerce_after_checkout_form', [ $this, 'render_billing_fields_config_placeholder' ] );
		add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'add_payment_methods_config_to_update_order_review_fragments' ] );
	}

	/**
	 * Registers all scripts, necessary for the gateway.
	 */
	public function register_scripts() {
		if ( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) ) {
			return;
		}
		WC_Payments_Utils::register_stripe_js();

		$script_dependencies = [ 'stripe', 'wc-checkout', 'wp-i18n' ];

		if ( $this->gateway->supports( 'tokenization' ) ) {
			$script_dependencies[] = 'woocommerce-tokenization-form';
		}

		Fraud_Prevention_Service::maybe_append_fraud_prevention_token();

		WC_Payments::register_script_with_dependencies( 'wcpay-upe-checkout', 'dist/checkout', $script_dependencies );
	}

	/**
	 * Registers scripts necessary for the gateway, even when cart order total is 0.
	 * This is done so that if the cart is modified via AJAX on checkout,
	 * the scripts are still loaded.
	 */
	public function register_scripts_for_zero_order_total() {
		if (
			isset( WC()->cart ) &&
			! WC()->cart->is_empty() &&
			! WC()->cart->needs_payment() &&
			is_checkout() &&
			! has_block( 'woocommerce/checkout' ) &&
			! wp_script_is( 'wcpay-upe-checkout', 'enqueued' )
		) {
			$this->load_checkout_scripts();
		}
	}

	/**
	 * Sometimes the filters can remove the payment gateway from the checkout page which results in the payment fields not being displayed.
	 * This could prevent loading of the payment fields (checkout) scripts.
	 * This function ensures that these scripts are loaded.
	 */
	public function maybe_load_checkout_scripts() {
		if ( is_checkout() && ! wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) ) {
			$this->load_checkout_scripts();
		}
	}

	/**
	 * Ensures the checkout scripts load on the Pay for Order endpoint even when the
	 * pay-for-order form is not rendered.
	 *
	 * For guest orders past WooCommerce's email-verification grace period, core renders
	 * the "Verify email" form instead of the pay-for-order form. In that case neither
	 * `payment_fields()` nor the `woocommerce_after_checkout_form` fallback runs, so
	 * `wcpay-upe-checkout` is not enqueued. When a 3DS payment then returns to the
	 * order-pay URL with a `#wcpay-confirm-...` fragment, there is no script to process
	 * the authentication continuation and the shopper is stuck on the verification form.
	 *
	 * Loading the scripts here — keyed on the checkout pay page rather than on the
	 * form being rendered — lets
	 * the existing on-load continuation logic complete the payment. It runs on wp_footer so that, on a
	 * normal pay-for-order page, payment_fields() has already enqueued the script during the
	 * render and the not-already-enqueued guard below makes this a no-op — payment_fields()
	 * keeps ownership of the full asset setup (CSS, wcpayCustomerData, action hooks). See
	 * WOOPMNT-6405.
	 */
	public function maybe_load_pay_for_order_scripts() {
		if ( 'yes' !== $this->gateway->enabled ) {
			return;
		}

		if ( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) ) {
			return;
		}

		if ( ! $this->is_valid_pay_for_order_endpoint() ) {
			return;
		}

		$this->load_checkout_scripts();
	}

	/**
	 * Checks whether the current request is a Pay for Order checkout page the current user is
	 * allowed to pay, independent of whether the pay-for-order form is rendered.
	 *
	 * See WOOPMNT-6405.
	 *
	 * @return bool
	 */
	private function is_valid_pay_for_order_endpoint(): bool {
		if ( ! is_checkout_pay_page() ) {
			return false;
		}

		$order = WC_Payments_Utils::get_authorized_order_from_payment_link();

		return $order instanceof \WC_Order && $order->needs_payment();
	}

	/**
	 * Gets the enabled billing fields with whether each is required, and the country whose address locale
	 * WooCommerce applied to them, so the client can tell a field the store made optional from one that country
	 * leaves optional.
	 *
	 * The country mirrors WC_Checkout::initialize_checkout_fields(), which does not expose the one it used.
	 *
	 * @param WC_Checkout $checkout The checkout that builds the fields.
	 * @return array Values for the enabledBillingFields and enabledBillingFieldsCountry config keys.
	 */
	private function get_billing_fields_config( WC_Checkout $checkout ): array {
		$enabled_billing_fields = [];
		foreach ( $checkout->get_checkout_fields( 'billing' ) as $billing_field => $billing_field_options ) {
			if ( ! isset( $billing_field_options['enabled'] ) || $billing_field_options['enabled'] ) {
				$enabled_billing_fields[ $billing_field ] = [
					// As WooCommerce validates it: a store's '0' makes the field optional.
					'required' => ! empty( $billing_field_options['required'] ),
				];
			}
		}

		$country = $checkout->get_value( 'billing_country' );
		$country = empty( $country ) ? WC()->countries->get_base_country() : $country;
		$allowed = WC()->countries->get_allowed_countries();

		return [
			'enabledBillingFields'        => $enabled_billing_fields,
			'enabledBillingFieldsCountry' => array_key_exists( $country, $allowed ) ? $country : (string) key( $allowed ),
		];
	}

	/**
	 * Gets the billing fields config for the country the shopper picked, as WooCommerce builds the fields when the
	 * order is placed, where the posted country wins.
	 *
	 * During a checkout update, WC_Checkout can hold fields for another country: built before the session took the
	 * new one, or for the renewal order's country that WooCommerce Subscriptions returns from get_value().
	 *
	 * When a plugin uses woocommerce_checkout_init, a field WooCommerce requires may be sent as optional or left out.
	 *
	 * @return array Values for the enabledBillingFields and enabledBillingFieldsCountry config keys.
	 */
	private function get_billing_fields_config_for_session_country(): array {
		$country             = WC()->customer->get_billing_country();
		$use_session_country = static function ( $value, $input ) use ( $country ) {
			return 'billing_country' === $input ? $country : $value;
		};

		add_filter( 'woocommerce_checkout_get_value', $use_session_country, PHP_INT_MAX, 2 );
		try {
			// A checkout of its own, so the fields WC_Checkout cached for this request stay as they are.
			$config = $this->get_billing_fields_config( new WC_Checkout() );
		} finally {
			remove_filter( 'woocommerce_checkout_get_value', $use_session_country, PHP_INT_MAX );
		}

		if ( has_action( 'woocommerce_checkout_init' ) ) {
			// WooCommerce runs this hook once, so only its own checkout has the fields a plugin changed there. Those can
			// be for another country, so a field is required only when both agree: asking for too much blocks the payment.
			$shared_fields                  = $this->get_billing_fields_config( WC()->checkout() )['enabledBillingFields'];
			$config['enabledBillingFields'] = array_intersect_key( $config['enabledBillingFields'], $shared_fields );
			foreach ( $config['enabledBillingFields'] as $billing_field => $options ) {
				$config['enabledBillingFields'][ $billing_field ]['required'] = $options['required'] && $shared_fields[ $billing_field ]['required'];
			}
		}

		return $config;
	}

	/**
	 * Generates the configuration values, needed for payment fields.
	 *
	 * Isolated as a separate method in order to be available both
	 * during the classic checkout, as well as the checkout block.
	 *
	 * @return array
	 */
	public function get_payment_fields_js_config() {
		// Needed to init the hooks.
		WC_Checkout::instance();

		// The registered card gateway is more reliable than $this->gateway, but if it isn't available for any reason, fall back to the gateway provided to this checkout class.
		$gateway = WC_Payments::get_gateway() ?? $this->gateway;

		$js_config = [
			'publishableKey'                    => $this->account->get_publishable_key( WC_Payments::mode()->is_test() ),
			'testMode'                          => WC_Payments::mode()->is_test(),
			'accountId'                         => $this->account->get_stripe_account_id(),
			'ajaxUrl'                           => admin_url( 'admin-ajax.php' ),
			'wcAjaxUrl'                         => WC_AJAX::get_endpoint( '%%endpoint%%' ),
			'createSetupIntentNonce'            => wp_create_nonce( 'wcpay_create_setup_intent_nonce' ),
			'initWooPayNonce'                   => wp_create_nonce( 'wcpay_init_woopay_nonce' ),
			'genericErrorMessage'               => __( 'There was a problem processing the payment. Please check your email inbox and refresh the page to try again.', 'woocommerce-payments' ),
			'fraudServices'                     => $this->fraud_service->get_fraud_services_config(),
			'stripeJsUrl'                       => WC_Payments_Utils::get_stripe_js_url(),
			'features'                          => $this->gateway->supports,
			'forceNetworkSavedCards'            => WC_Payments::is_network_saved_cards_enabled() || $gateway->should_use_stripe_platform_on_checkout_page(),
			'locale'                            => WC_Payments_Utils::convert_to_stripe_locale( get_locale() ),
			'isPreview'                         => is_preview(),
			'isSavedCardsEnabled'               => $this->gateway->is_saved_cards_enabled(),
			'isWooPayEnabled'                   => $this->woopay_util->should_enable_woopay( $this->gateway ) && $this->woopay_util->should_enable_woopay_on_guest_checkout(),
			'isWoopayExpressCheckoutEnabled'    => $this->woopay_util->is_woopay_express_checkout_enabled(),
			'isWoopayFirstPartyAuthEnabled'     => $this->woopay_util->is_woopay_first_party_auth_enabled(),
			'isWooPayEmailInputEnabled'         => $this->woopay_util->is_woopay_email_input_enabled(),
			'isWooPayDirectCheckoutEnabled'     => WC_Payments_Features::is_woopay_direct_checkout_enabled(),
			'isWooPayGlobalThemeSupportEnabled' => $this->gateway->is_woopay_global_theme_support_enabled(),
			'isShortcodeCheckout'               => is_checkout() && ! has_block( 'woocommerce/checkout' ),
			'woopayHost'                        => WooPay_Utilities::get_woopay_url(),
			'platformTrackerNonce'              => wp_create_nonce( 'platform_tracks_nonce' ),
			/**
			 * Filters the account ID used for payment intent confirmation.
			 *
			 * @since 3.9.0
			 *
			 * @param string $account_id The account ID for intent confirmation.
			 */
			'accountIdForIntentConfirmation'    => apply_filters( 'wc_payments_account_id_for_intent_confirmation', '' ),
			'wcpayVersionNumber'                => WC_Payments::get_code_version(),
			'woopaySignatureNonce'              => wp_create_nonce( 'woopay_signature_nonce' ),
			'woopaySessionNonce'                => wp_create_nonce( 'woopay_session_nonce' ),
			'woopaySaveUserNonce'               => wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION ),
			'woopayMerchantId'                  => Jetpack_Options::get_option( 'id' ),
			'icon'                              => $this->gateway->get_icon_url(),
			'woopayMinimumSessionData'          => WooPay_Session::get_woopay_minimum_session_data(),
		];

		// Provide the admin nonce when previewing in the Customizer so the
		// frontend can POST the live appearance to the admin endpoint.
		if ( is_customize_preview() && current_user_can( 'manage_woocommerce' ) ) {
			$js_config['adminAppearanceNonce'] = wp_create_nonce( 'wcpay_admin_woopay_appearance_nonce' );
		}

		$payment_fields = $js_config;

		$payment_fields['gatewayId']                = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$payment_fields['isCheckout']               = is_checkout();
		$payment_fields['paymentMethodsConfig']     = $this->get_enabled_payment_method_config();
		$payment_fields['testMode']                 = WC_Payments::mode()->is_test();
		$payment_fields['cartContainsSubscription'] = $this->gateway->is_subscription_item_in_cart();
		$payment_fields['currency']                 = get_woocommerce_currency();
		$payment_fields['stylesCacheVersion']       = WC_Payments_Styles_Cache::get_styles_cache_version();
		$cart_total                                 = ( WC()->cart ? WC()->cart->get_total( '' ) : 0 );
		$payment_fields['cartTotal']                = WC_Payments_Utils::prepare_amount( $cart_total, get_woocommerce_currency() );

		$payment_fields = array_merge( $payment_fields, $this->get_billing_fields_config( WC()->checkout() ) );

		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			if ( $this->gateway->is_subscriptions_enabled() && $this->gateway->is_changing_payment_method_for_subscription() ) {
				$payment_fields['isChangingPayment'] = true;
				return $payment_fields; // nosemgrep: audit.php.wp.security.xss.query-arg -- server generated url is passed in.
			}

			$order = WC_Payments_Utils::get_authorized_order_from_payment_link();

			// The pay form needs the order's total. WooCommerce checks the visitor before rendering it,
			// so a check that can't run here still sends the total.
			if ( $order instanceof \WC_Order && WC_Payments_Utils::may_see_order_billing_details( $order, WC_Payments_Utils::get_email_from_verify_form(), true ) ) {
				$payment_fields['isOrderPay'] = true;
				$payment_fields['orderId']    = $order->get_id();
				$order_currency               = $order->get_currency();
				$payment_fields['currency']   = $order_currency;
				$payment_fields['cartTotal']  = WC_Payments_Utils::prepare_amount( $order->get_total(), $order_currency );
			}
		}

		// Get the store base country.
		$payment_fields['storeCountry'] = WC()->countries->get_base_country();

		// Whether express checkout methods (Apple Pay, Google Pay, Amazon Pay) should be displayed
		// in the payment methods list instead of as separate express buttons.
		$payment_fields['isExpressCheckoutInPaymentMethodsEnabled'] = \WC_Payments::get_gateway()->is_express_checkout_in_payment_methods_enabled();

		/**
		 * Allows filtering of the JS config for the payment fields.
		 *
		 * @since 5.2.0
		 *
		 * @param array $js_config The JS config for the payment fields.
		 */
		return apply_filters( 'wcpay_payment_fields_js_config', $payment_fields ); // nosemgrep: audit.php.wp.security.xss.query-arg -- server generated url is passed in.
	}

	/**
	 * Gets payment method settings to pass to client scripts
	 *
	 * @return array
	 */
	public function get_enabled_payment_method_config() {
		$settings = [];
		// Amount limits are left out so a method that the billing country or a coupon later brings within its limits is
		// already registered on block checkout and has its Stripe element on shortcode checkout. The available gateways
		// list still decides whether each method is shown.
		$enabled_payment_methods = $this->gateway->get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits();

		// When "express checkout in payment methods" setting is enabled, add express checkout
		// methods to the list. They're not in upe_enabled_payment_method_ids by default since
		// they're normally registered separately via registerExpressPaymentMethod() in JS.
		// Use the card gateway (main gateway) for this check, because $this->gateway
		// can be mutated by set_gateway() during shortcode checkout rendering.
		$card_gateway                           = \WC_Payments::get_gateway();
		$is_express_checkout_in_payment_methods = $card_gateway->is_express_checkout_in_payment_methods_enabled();

		if ( $is_express_checkout_in_payment_methods ) {
			// Add Apple Pay and Google Pay if payment request is enabled.
			if ( $card_gateway->is_payment_request_enabled() ) {
				$enabled_payment_methods[] = 'apple_pay';
				$enabled_payment_methods[] = 'google_pay';
			}

			// Add Amazon Pay if the feature flag is enabled and the gateway is enabled.
			if ( WC_Payments_Features::is_amazon_pay_enabled() ) {
				$amazon_pay_gateway = \WC_Payments::get_payment_gateway_by_id( 'amazon_pay' );
				if ( $amazon_pay_gateway && $amazon_pay_gateway->is_enabled() ) {
					$enabled_payment_methods[] = 'amazon_pay';
				}
			}
		}

		foreach ( $enabled_payment_methods as $payment_method_id ) {
			if ( Payment_Method::LINK === $payment_method_id && ! $this->is_link_shown_at_checkout( $enabled_payment_methods ) ) {
				continue;
			}

			// Skip express checkout methods if they somehow got into the list, but the setting
			// is not enabled (it shouldn't happen with normal code flow - adding just in case).
			$payment_method = $this->gateway->wc_payments_get_payment_method_by_id( $payment_method_id );
			if ( $payment_method && $payment_method->is_express_checkout() ) {
				if ( ! $is_express_checkout_in_payment_methods ) {
					continue;
				}
			}

			$settings[ $payment_method_id ] = $this->get_config_for_payment_method( $payment_method_id, $this->account->get_account_country(), $enabled_payment_methods );
		}

		return $settings;
	}

	/**
	 * Adds dynamic payment fields config to the update_order_review AJAX response fragments.
	 *
	 * This allows the frontend to refresh the available payment methods and currency
	 * when the billing country changes during checkout. This is particularly important
	 * for stores using plugins that change currency based on customer location, ensuring
	 * that payment methods restricted by country/currency are properly updated.
	 *
	 * @param array $fragments The fragments to be updated.
	 * @return array The updated fragments.
	 */
	public function add_payment_methods_config_to_update_order_review_fragments( $fragments ) {
		if ( ! isset( $fragments['.woocommerce-checkout-payment'] ) ) {
			return $fragments;
		}

		// I'm calling the base method (rather than reconstructing the pieces individually), so that we can also take advantage of the hooks/filters.
		// It's a little heavier in computation, but it gives a more accurate result.
		$js_config = $this->get_payment_fields_js_config();

		$fragments['.woocommerce-checkout-payment'] .= sprintf(
			'<script>window.wcpay_upe_config && Object.assign( window.wcpay_upe_config, %s );</script>',
			wp_json_encode(
				[
					'paymentMethodsConfig' => $js_config['paymentMethodsConfig'],
					'currency'             => $js_config['currency'],
					'cartTotal'            => $js_config['cartTotal'],
				]
			)
		);

		// The store may change which fields it requires with the country or shipping method. A fragment of its own,
		// since WooCommerce re-renders the payment section, clearing the card typed into it, whenever that fragment changes.
		$fragments[ '#' . self::BILLING_FIELDS_CONFIG_ID ] = sprintf(
			'<script id="%s">window.wcpay_upe_config && Object.assign( window.wcpay_upe_config, %s );</script>',
			self::BILLING_FIELDS_CONFIG_ID,
			wp_json_encode( $this->get_billing_fields_config_for_session_country() )
		);

		return $fragments;
	}

	/**
	 * Renders the element the checkout's update_order_review response replaces with the current billing field settings.
	 */
	public function render_billing_fields_config_placeholder() {
		printf( '<script id="%s"></script>', esc_attr( self::BILLING_FIELDS_CONFIG_ID ) );
	}

	/**
	 * Gets the config for all payment methods.
	 *
	 * @return array
	 */
	public function get_all_payment_method_config() {
		$payment_method_configs = [];

		// Get all the registered payment methods.
		$registered_payment_methods = array_keys( $this->gateway->get_payment_methods() );

		foreach ( $registered_payment_methods as $payment_method_id ) {
			// This feeds static payment method data to admin screens, not checkout, so it passes no checkout
			// list and the Link save prompt rule (and its filter) does not run here.
			$payment_method_configs[ $payment_method_id ] = $this->get_config_for_payment_method( $payment_method_id, $this->account->get_account_country(), [] );
		}

		return $payment_method_configs;
	}

	/**
	 * Renders the UPE input fields needed to get the user's payment information on the checkout page.
	 *
	 * We also add the JavaScript which drives the UI.
	 */
	public function payment_fields() {
		try {
			$display_tokenization = $this->gateway->supports( 'tokenization' ) && ( is_checkout() || is_add_payment_method_page() );

			/**
			 * Localizing scripts within shortcodes does not work in WP 5.9,
			 * but we need `$this->get_payment_fields_js_config` to be called
			 * before `$this->saved_payment_methods()`.
			 */
			if ( ! wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) ) {
				$payment_fields = $this->get_payment_fields_js_config();
				wp_enqueue_script( 'wcpay-upe-checkout' );
				/**
				 * We can't localize the script right away since at this point is not registered yet.
				 * We also need to make sure it that it only runs once (using a dummy action), even if
				 * there are multiple payment methods available; otherwise the data will be overwritten
				 * which is pointless.
				 *
				 * The same applies for `wcpayCustomerData` a few lines below.
				 */
				add_action(
					'wp_footer',
					function () use ( $payment_fields ) {
						if ( ! did_action( '__wcpay_upe_config_localized' ) ) {
							wp_localize_script( 'wcpay-upe-checkout', 'wcpay_upe_config', $payment_fields );
						}
						/**
						 * Fires once the UPE config has been localized, to guard against duplicate localization.
						 *
						 * @since 8.5.0
						 */
						do_action( '__wcpay_upe_config_localized' );
					}
				);

				$prepared_customer_data = $this->customer_service->get_prepared_customer_data();
				if ( ! empty( $prepared_customer_data ) ) {
					add_action(
						'wp_footer',
						function () use ( $prepared_customer_data ) {
							if ( ! did_action( '__wcpay_customer_data_localized' ) ) {
								wp_localize_script( 'wcpay-upe-checkout', 'wcpayCustomerData', $prepared_customer_data );
							}
							/**
							 * Fires once the customer data has been localized, to guard against duplicate localization.
							 *
							 * @since 8.5.0
							 */
							do_action( '__wcpay_customer_data_localized' );
						}
					);
				}

				WC_Payments_Utils::enqueue_style(
					'wcpay-upe-checkout',
					AssetLocator::get_url( 'dist/checkout.css' ),
					[],
					WC_Payments::get_file_version( 'dist/checkout.css' ),
					'all'
				);
			}

			?>
			<div class="wcpay-upe-form"
				data-payment-method-type="<?php echo esc_attr( $this->gateway->get_stripe_id() ); ?>"
				>
				<?php

				// Output the form HTML.
				if ( ! empty( $this->gateway->get_description() ) ) :
					?>
				<p><?php echo wp_kses_post( $this->gateway->get_description() ); ?></p>
					<?php
			endif;

				if ( WC_Payments::mode()->is_test() && false !== $this->gateway->get_payment_method()->get_testing_instructions( $this->account->get_account_country() ) ) :
					?>
				<p class="testmode-info">
					<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							echo WC_Payments_Utils::esc_interpolated_html(
							/* translators: link to Stripe testing page */
								$this->gateway->get_payment_method()->get_testing_instructions( $this->account->get_account_country() ),
								[
									'a'      => '<a href="https://woocommerce.com/document/woopayments/testing-and-troubleshooting/testing/#test-cards" target="_blank">',
									'strong' => '<strong>',
									'number' => '<button type="button" class="js-woopayments-copy-test-number" aria-label="' . esc_attr( __( 'Click to copy the test number to clipboard', 'woocommerce-payments' ) ) . '" title="' . esc_attr( __( 'Copy to clipboard', 'woocommerce-payments' ) ) . '"><i></i><span>',
								]
							);
					?>
				</p>
					<?php
			endif;

				if ( $display_tokenization ) {
					$this->gateway->tokenization_script();
					// avoid showing saved payment methods on my-accounts add payment method page.
					if ( ! is_add_payment_method_page() ) {
						$this->gateway->saved_payment_methods();
					}
				}
				?>

			<fieldset style="padding: 7px" class="wc-payment-form">
				<?php
					$this->gateway->display_gateway_html();
				if ( $this->gateway->is_saved_cards_enabled() && $this->gateway->should_support_saved_payments() ) {
					/**
					 * Filters whether to display the "save payment method" checkbox.
					 *
					 * Returning false forces saving: the checkbox is rendered hidden and checked. Returning true
					 * does not show the checkbox for cards when Link is shown, as Link offers its own save prompt;
					 * use the `wcpay_link_replaces_card_save_prompt` filter to keep it.
					 *
					 * @since 1.3.0
					 *
					 * @param bool $display_tokenization Whether tokenization is being displayed.
					 */
					$force_save_payment = ( $display_tokenization && ! apply_filters( 'wc_payments_display_save_payment_method_checkbox', $display_tokenization ) ) || is_add_payment_method_page();
					if ( $force_save_payment || ( is_user_logged_in() && ! $this->is_card_saving_handled_by_link( $this->gateway->get_stripe_id() ) ) ) {
						$this->gateway->save_payment_method_checkbox( $force_save_payment );
					}
				}
				?>

			</fieldset>
			</div>
			<?php

			/**
			 * Fires after the UPE payment fields have been rendered.
			 *
			 * @since 3.4.0
			 *
			 * @param string $gateway_id The gateway ID.
			 */
			do_action( 'wcpay_payment_fields_upe', $this->gateway->id );

		} catch ( \Exception $e ) {
			// Output the error message.
			Logger::log( 'Error: ' . $e->getMessage() );
			?>
			<div>
				<?php
				echo esc_html__( 'An error was encountered when preparing the payment form. Please try again later.', 'woocommerce-payments' );
				?>
			</div>
			<?php
		}
	}

	/**
	 * Set gateway
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @return void
	 */
	public function set_gateway( $payment_method_id ) {
		if ( null !== $payment_method_id ) {
			$this->gateway = $this->gateway->wc_payments_get_payment_gateway_by_id( $payment_method_id );
		}
	}

	/**
	 * Gets the config for a payment method.
	 *
	 * @param string   $payment_method_id           The payment method ID.
	 * @param string   $account_country             The account country.
	 * @param string[] $checkout_payment_method_ids Payment method IDs enabled at checkout; empty outside checkout, which skips the Link save rule.
	 * @return array
	 */
	private function get_config_for_payment_method( $payment_method_id, $account_country, array $checkout_payment_method_ids ) {
		$payment_method = $this->gateway->wc_payments_get_payment_method_by_id( $payment_method_id );

		if ( ! $payment_method ) {
			return [];
		}

		$config = [
			'isReusable'        => $payment_method->is_reusable(),
			'isBnpl'            => $payment_method->is_bnpl(),
			'isExpressCheckout' => $payment_method->is_express_checkout(),
			'title'             => $payment_method->get_title( $account_country ),
			'icon'              => $payment_method->get_icon( $account_country ),
			'darkIcon'          => $payment_method->get_dark_icon( $account_country ),
			'showSaveOption'    => $this->should_upe_payment_method_show_save_option( $payment_method, $checkout_payment_method_ids ),
			'countries'         => $payment_method->get_countries(),
		];

		$gateway_for_payment_method = $this->gateway->wc_payments_get_payment_gateway_by_id( $payment_method_id );
		if ( ! $gateway_for_payment_method ) {
			return [];
		}
		$config['gatewayId']           = $gateway_for_payment_method->id;
		$config['testingInstructions'] = WC_Payments_Utils::esc_interpolated_html(
			/* translators: link to Stripe testing page */
			$payment_method->get_testing_instructions( $account_country ),
			[
				'a'      => '<a href="https://woocommerce.com/document/woopayments/testing-and-troubleshooting/testing/#test-cards" target="_blank">',
				'strong' => '<strong>',
				'number' => '<button type="button" class="js-woopayments-copy-test-number" aria-label="' . esc_attr( __( 'Click to copy the test number to clipboard', 'woocommerce-payments' ) ) . '" title="' . esc_attr( __( 'Copy to clipboard', 'woocommerce-payments' ) ) . '"><i></i><span>',
			]
		);

		$should_enable_network_saved_cards = Payment_Method::CARD === $payment_method_id && WC_Payments::is_network_saved_cards_enabled();
		$config['forceNetworkSavedCards']  = $should_enable_network_saved_cards || $gateway_for_payment_method->should_use_stripe_platform_on_checkout_page();

		return $config;
	}

	/**
	 * Checks if the save option for a payment method should be displayed or not.
	 *
	 * @param UPE_Payment_Method $payment_method              UPE Payment Method instance.
	 * @param string[]           $checkout_payment_method_ids Payment method IDs enabled at checkout; empty outside checkout.
	 * @return bool - True if the payment method is reusable, the saved cards feature is enabled for the gateway and there is no subscription item in the cart. False for cards when WooPay is enabled for a logged-in shopper, and when Link is shown unless the `wcpay_link_replaces_card_save_prompt` filter keeps the store prompt.
	 */
	private function should_upe_payment_method_show_save_option( $payment_method, array $checkout_payment_method_ids ) {
		if ( $payment_method->get_id() === Payment_Method::CARD && is_user_logged_in() && WC_Payments_Features::is_woopay_enabled() ) {
			return false;
		}

		if ( ! $payment_method->is_reusable() || ! $this->gateway->is_saved_cards_enabled() || $this->gateway->is_subscription_item_in_cart() ) {
			return false;
		}

		return ! $this->is_card_saving_handled_by_link( $payment_method->get_id(), $checkout_payment_method_ids );
	}

	/**
	 * Whether Link offers its own save prompt for this payment method, so the store's prompt is not shown.
	 *
	 * Link renders a "save my info" prompt inside the card Payment Element, so offering the store's
	 * prompt too shows the shopper two save options. Saving that the store forces (e.g. for
	 * subscriptions) is not affected. The `wcpay_link_replaces_card_save_prompt` filter can keep
	 * the store's prompt.
	 *
	 * @param string        $payment_method_id           The payment method ID.
	 * @param string[]|null $checkout_payment_method_ids Payment method IDs enabled at checkout, fetched when not given.
	 * @return bool
	 */
	private function is_card_saving_handled_by_link( $payment_method_id, ?array $checkout_payment_method_ids = null ): bool {
		if ( Payment_Method::CARD !== $payment_method_id ) {
			return false;
		}

		if ( null === $checkout_payment_method_ids ) {
			$checkout_payment_method_ids = $this->gateway->get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits();
		}

		if ( ! $this->is_link_shown_at_checkout( $checkout_payment_method_ids ) ) {
			return false;
		}

		/**
		 * Filters whether Link's own save prompt replaces the store's save prompt for cards.
		 *
		 * Runs whenever the payment methods config is built for cards while Link is shown, which
		 * includes the block editor, cart and product pages (for express checkout) and tracking,
		 * not only checkout. Callbacks must not assume a cart or checkout context.
		 *
		 * Return false to keep offering the store's "Save payment information to my account" option
		 * for cards, on classic and blocks checkout; shoppers then see both prompts. Only a boolean
		 * false keeps the store prompt; any other value leaves it hidden.
		 *
		 * @since 11.4.0
		 *
		 * @param bool $link_replaces_prompt Whether the store's save prompt is hidden for cards. Default true.
		 */
		return false !== apply_filters( 'wcpay_link_replaces_card_save_prompt', true );
	}

	/**
	 * Whether Link reaches the checkout's payment methods config, which the client uses to render Link.
	 *
	 * Link ticked in the settings is not enough: it must survive the checkout filter (capability,
	 * currency, country) and have an account fees entry.
	 *
	 * @param string[] $checkout_payment_method_ids Payment method IDs enabled at checkout.
	 * @return bool
	 */
	private function is_link_shown_at_checkout( array $checkout_payment_method_ids ): bool {
		return in_array( Payment_Method::LINK, $checkout_payment_method_ids, true )
			&& array_key_exists( Payment_Method::LINK, $this->account->get_fees() );
	}

	/**
	 * Load the checkout scripts.
	 */
	private function load_checkout_scripts() {
		WC_Payments::get_gateway()->tokenization_script();
		$script_handle = 'wcpay-upe-checkout';
		$js_object     = 'wcpay_upe_config';
		wp_localize_script( $script_handle, $js_object, WC_Payments::get_wc_payments_checkout()->get_payment_fields_js_config() );
		wp_enqueue_script( $script_handle );
	}
}
