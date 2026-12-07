<?php
/**
 * Link Payment Method Definition
 *
 * @package WCPay\PaymentMethods\Configs\Definitions
 */

namespace WCPay\PaymentMethods\Configs\Definitions;

use WCPay\Constants\Country_Code;
use WCPay\PaymentMethods\Configs\Interfaces\PaymentMethodDefinitionInterface;
use WCPay\PaymentMethods\Configs\Constants\PaymentMethodCapability;
use WCPay\Constants\Currency_Code;
use WCPay\PaymentMethods\Configs\Utils\PaymentMethodUtils;

/**
 * Class implementing the Link payment method definition.
 */
class LinkDefinition implements PaymentMethodDefinitionInterface {

	const FUNDING_SOURCE_BANK = 'bank';
	const FUNDING_SOURCE_CARD = 'card';

	/**
	 * Get the internal ID for the payment method
	 *
	 * @return string
	 */
	public static function get_id(): string {
		return 'link';
	}

	/**
	 * Get the keywords for the payment method. These are used by the duplicate detection service.
	 *
	 * @return string[]
	 */
	public static function get_keywords(): array {
		return [ 'link', 'stripe link' ];
	}

	/**
	 * Get the Stripe payment method ID
	 *
	 * @return string
	 */
	public static function get_stripe_id(): string {
		return PaymentMethodUtils::get_stripe_id( self::get_id() );
	}

	/**
	 * Get the Stripe PaymentMethod type.
	 *
	 * @return string
	 */
	public static function get_stripe_payment_method_type(): string {
		return self::get_id();
	}

	/**
	 * Get the customer-facing title of the payment method
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string
	 */
	public static function get_title( ?string $account_country = null ): string {
		if ( Country_Code::UNITED_KINGDOM === $account_country ) {
			return __( 'Onelink', 'woocommerce-payments' );
		}

		return __( 'Link', 'woocommerce-payments' );
	}

	/**
	 * Get a dynamic title based on charge details from Stripe.
	 *
	 * @param string $_unused_account_country The merchant's account country.
	 * @param array  $_unused_payment_details The payment method details from the Stripe charge.
	 *
	 * @return string|null The dynamic title, or null to use the default get_title().
	 */
	public static function get_title_from_charge_details( string $_unused_account_country, array $_unused_payment_details ): ?string {
		return null;
	}

	/**
	 * Returns what funded a Link payment, from the charge's `funding_source_group`.
	 * Stripe documents fixed codes per Link group; any other group (Klarna, stablecoins, new ones) returns null.
	 * `lfsg_003` covers both Instant Bank Payments and Link balance, hence "bank" rather than "bank account".
	 *
	 * @param array|null $payment_method_details The payment method details from the Stripe charge.
	 *
	 * @return string|null `bank`, `card`, or null when unknown.
	 */
	public static function get_funding_source( ?array $payment_method_details ): ?string {
		$funding_source_group = $payment_method_details['link']['funding_source_group']
			?? $payment_method_details['card']['wallet']['link']['funding_source_group']
			?? null;

		switch ( $funding_source_group ) {
			case 'lfsg_000':
				return self::FUNDING_SOURCE_CARD;
			case 'lfsg_003':
				return self::FUNDING_SOURCE_BANK;
			default:
				return null;
		}
	}

	/**
	 * Get the label for what funded a Link payment, shown next to the Link logo.
	 *
	 * @param array|null $payment_method_details The payment method details from the Stripe charge.
	 *
	 * @return string|null The label, or null when the funding source is unknown.
	 */
	public static function get_funding_source_label( ?array $payment_method_details ): ?string {
		switch ( self::get_funding_source( $payment_method_details ) ) {
			case self::FUNDING_SOURCE_BANK:
				return __( 'Bank', 'woocommerce-payments' );
			case self::FUNDING_SOURCE_CARD:
				return __( 'Card', 'woocommerce-payments' );
			default:
				return null;
		}
	}

	/**
	 * Get the Link title with what funded the payment, e.g. "Link (bank)".
	 * Falls back to the plain title when the funding source is unknown.
	 *
	 * @param string|null $account_country        The merchant's account country.
	 * @param array|null  $payment_method_details The payment method details from the Stripe charge.
	 *
	 * @return string
	 */
	public static function get_title_with_funding_source( ?string $account_country, ?array $payment_method_details ): string {
		$title = self::get_title( $account_country );

		switch ( self::get_funding_source( $payment_method_details ) ) {
			case self::FUNDING_SOURCE_BANK:
				/* translators: %s: Link brand name (Link or Onelink) */
				return sprintf( __( '%s (bank)', 'woocommerce-payments' ), $title );
			case self::FUNDING_SOURCE_CARD:
				/* translators: %s: Link brand name (Link or Onelink) */
				return sprintf( __( '%s (card)', 'woocommerce-payments' ), $title );
			default:
				return $title;
		}
	}

	/**
	 * Get the title of the payment method for the settings page.
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string
	 */
	public static function get_settings_label( ?string $account_country = null ): string {
		return self::get_title( $account_country );
	}

	/**
	 * Get the customer-facing description of the payment method
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string
	 */
	public static function get_description( ?string $account_country = null ): string {
		if ( Country_Code::UNITED_KINGDOM === $account_country ) {
			return __( 'Onelink autofills your customers\' payment and shipping details to deliver an easy and seamless checkout experience.', 'woocommerce-payments' );
		}

		return __( 'Link autofills your customers\' payment and shipping details to deliver an easy and seamless checkout experience.', 'woocommerce-payments' );
	}

	/**
	 * Get the list of supported currencies
	 *
	 * @return string[] Array of currency codes
	 */
	public static function get_supported_currencies(): array {
		return [
			Currency_Code::UNITED_STATES_DOLLAR,
			Currency_Code::POUND_STERLING,
		];
	}

	/**
	 * Get the list of supported countries
	 *
	 * @param string|null $_unused_account_country Optional. The merchant's account country.
	 *
	 * @return string[] Array of country codes
	 */
	public static function get_supported_countries( ?string $_unused_account_country = null ): array {
		return [];
	}

	/**
	 * Get the payment method capabilities
	 *
	 * @return string[]
	 */
	public static function get_capabilities(): array {
		return [
			PaymentMethodCapability::REFUNDS,
			PaymentMethodCapability::TOKENIZATION,
		];
	}

	/**
	 * Get the URL for the payment method's icon
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string
	 */
	public static function get_icon_url( ?string $account_country = null ): string {
		if ( Country_Code::UNITED_KINGDOM === $account_country ) {
			return plugins_url( 'assets/images/payment-methods/onelink.svg', WCPAY_PLUGIN_FILE );
		}

		return plugins_url( 'assets/images/payment-methods/link.svg', WCPAY_PLUGIN_FILE );
	}

	/**
	 * Get the URL for the payment method's dark mode icon
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string Returns regular icon URL if no dark mode icon exists
	 */
	public static function get_dark_icon_url( ?string $account_country = null ): string {
		return self::get_icon_url( $account_country );
	}

	/**
	 * Get the URL for the payment method's settings icon
	 *
	 * @param string|null $account_country Optional. The merchant's account country.
	 *
	 * @return string
	 */
	public static function get_settings_icon_url( ?string $account_country = null ): string {
		return self::get_icon_url( $account_country );
	}

	/**
	 * Get the testing instructions for the payment method
	 *
	 * @param string $_unused_account_country The merchant's account country.
	 *
	 * @return string HTML string containing testing instructions
	 */
	public static function get_testing_instructions( string $_unused_account_country ): string {
		return '';
	}

	/**
	 * Get the currency limits for the payment method
	 *
	 * @return array<string,array<string,array{min:int,max:int}>>
	 */
	public static function get_limits_per_currency(): array {
		return [];
	}

	/**
	 * Whether this payment method is available for the given currency and country
	 *
	 * @param string $currency The currency code to check.
	 * @param string $account_country The merchant's account country.
	 *
	 * @return bool
	 */
	public static function is_available_for( string $currency, string $account_country ): bool {
		return PaymentMethodUtils::is_available_for( self::get_supported_currencies(), self::get_supported_countries( $account_country ), $currency, $account_country );
	}

	/**
	 * Get the minimum amount for this payment method for a given currency and country
	 *
	 * @param string $_unused_currency The currency code.
	 * @param string $_unused_country The country code.
	 *
	 * @return int|null The minimum amount or null if no minimum.
	 */
	public static function get_minimum_amount( string $_unused_currency, string $_unused_country ): ?int {
		return null;
	}

	/**
	 * Get the maximum amount for this payment method for a given currency and country
	 *
	 * @param string $_unused_currency The currency code.
	 * @param string $_unused_country The country code.
	 *
	 * @return int|null The maximum amount or null if no maximum.
	 */
	public static function get_maximum_amount( string $_unused_currency, string $_unused_country ): ?int {
		return null;
	}
}
