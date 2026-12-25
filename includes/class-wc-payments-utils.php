<?php
/**
 * Class WC_Payments_Utils
 *
 * @package WooCommerce\Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use WCPay\Exceptions\{ Amount_Too_Small_Exception, API_Exception, Connection_Exception };
use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Payment_Method;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;

/**
 * WC Payments Utils class
 */
class WC_Payments_Utils {

	/**
	 * Max depth used when processing arrays, for example in redact_array.
	 */
	const MAX_ARRAY_DEPTH = 10;

	/**
	 * Order meta data key that holds the currency of order's intent transaction.
	 */
	const ORDER_INTENT_CURRENCY_META_KEY = '_wcpay_intent_currency';

	/**
	 * Force disconnected flag name.
	 */
	const FORCE_DISCONNECTED_FLAG_NAME = 'wcpaydev_force_disconnected';

	/**
	 * The Store API route patterns that should be handled by the WooPay session handler.
	 */
	const STORE_API_ROUTE_PATTERNS = [
		'@^\/wc\/store(\/v[\d]+)?\/cart$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/add-item$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/remove-item$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/apply-coupon$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/remove-coupon$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/select-shipping-rate$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/update-customer$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/update-item$@',
		'@^\/wc\/store(\/v[\d]+)?\/cart\/extensions$@',
		'@^\/wc\/store(\/v[\d]+)?\/checkout\/(?P<id>[\d]+)@',
		'@^\/wc\/store(\/v[\d]+)?\/checkout$@',
		'@^\/wc\/store(\/v[\d]+)?\/order\/(?P<id>[\d]+)@',
		// The route below is not a Store API route. However, this REST endpoint is used by WooPay to indirectly reach the Store API.
		// By adding it to this list, we're able to identify the user and load the correct session for this route.
		'@^\/payments\/woopay\/session$@',
	];

	/**
	 * Decode HTML entities consistently across supported PHP versions.
	 *
	 * PHP 8.1 changed the default flags. Specify those defaults explicitly so
	 * quotes and invalid character sequences are handled consistently on older PHP versions too.
	 *
	 * @todo Simplify this helper when PHP 8.1 becomes the minimum supported version.
	 *
	 * @param string $value Text containing HTML entities.
	 * @return string Decoded text.
	 */
	public static function decode_html_entities( string $value ): string {
		return html_entity_decode( $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401 );
	}

	/**
	 * Explains to merchants what turned development mode on.
	 *
	 * Development mode has several triggers, so naming the active one keeps merchants from looking in the wrong place.
	 * Only the first trigger is named, in the order the mode records them.
	 *
	 * @see \WCPay\Core\Mode::get_dev_mode_triggers()
	 *
	 * @param string[] $triggers The development mode triggers.
	 * @return string The explanation, or an empty string when no trigger has a merchant-facing explanation.
	 */
	public static function get_dev_mode_reason( array $triggers ): string {
		$trigger = (string) ( $triggers[0] ?? '' );

		if ( 'WCPAY_DEV_MODE' === $trigger ) {
			return __( 'The WCPAY_DEV_MODE constant is set.', 'woocommerce-payments' );
		}
		if ( 'WP_ENVIRONMENT_TYPE=staging' === $trigger ) {
			return __( 'This site is set up as a staging site.', 'woocommerce-payments' );
		}
		if ( 'WP_ENVIRONMENT_TYPE=development' === $trigger ) {
			return __( 'This site is set up as a development site.', 'woocommerce-payments' );
		}
		if ( 0 === strpos( $trigger, 'WP_DEVELOPMENT_MODE=' ) ) {
			return __( 'The WP_DEVELOPMENT_MODE constant is set.', 'woocommerce-payments' );
		}
		if ( 'wcpay_dev_mode filter' === $trigger ) {
			return __( 'A plugin or custom code turned it on using the wcpay_dev_mode filter.', 'woocommerce-payments' );
		}

		return '';
	}

	/**
	 * Mirrors JS's createInterpolateElement functionality.
	 * Returns a string where angle brackets expressions are replaced with unescaped html while the rest is escaped.
	 *
	 * @param string $text string to process.
	 * @param array  $element_map map of elements to not escape.
	 *
	 * @return string String where all of the html was escaped, except for the tags specified in element map.
	 */
	public static function esc_interpolated_html( $text, $element_map ) {
		// Regex to match string expressions wrapped in angle brackets.
		$tokenizer    = '/<(\/)?(\w+)\s*(\/)?>/';
		$string_queue = [];
		$token_queue  = [];
		$last_mapped  = true;
		// Start with a copy of the string.
		$processed = $text;

		// Match every angle bracket expression.
		while ( preg_match( $tokenizer, $processed, $matches ) ) {
			$matched = $matches[0];
			$token   = $matches[2];
			// Determine if the expression is closing (</a>) or self-closed (<img />).
			$is_closing     = ! empty( $matches[1] );
			$is_self_closed = ! empty( $matches[3] );

			// Split the string on the current matched token.
			$split = explode( $matched, $processed, 2 );
			if ( $last_mapped ) {
				// If the previous token was present in the element map, or we're at the start, put the string between it and the current token in the queue.
				$string_queue[] = $split[0];
			} else {
				// If the previous token was not found in the elements map, append it together with the string before the current token to the last item in the queue.
				$string_queue[ count( $string_queue ) - 1 ] .= $split[0];
			}
			// String is now the bit after the current token.
			$processed = $split[1];

			// Check if the current token is in the map.
			if ( isset( $element_map[ $token ] ) ) {
				preg_match( '/^<(\w+)(\s.+?)?\/?>$/', $element_map[ $token ], $map_matches );
				if ( ! $map_matches ) {
					// Should not happen with the properly formatted html as map value. Return the whole string escaped.
					return esc_html( $text );
				}
				// Add the matched token and its attributes into the token queue. It will not be escaped when constructing the final string.
				$tag   = $map_matches[1];
				$attrs = isset( $map_matches[2] ) ? $map_matches[2] : '';
				if ( $is_closing ) {
					$token_queue[] = '</' . $tag . '>';
				} elseif ( $is_self_closed ) {
					$token_queue[] = '<' . $tag . $attrs . '/>';
				} else {
					$token_queue[] = '<' . $tag . $attrs . '>';
				}

				// Mark the current token as found in the map.
				$last_mapped = true;
			} else {
				// Append the current token into the string queue. It will be escaped.
				$string_queue[ count( $string_queue ) - 1 ] .= $matched;
				// Mark the current token as not found in the map.
				$last_mapped = false;
			}
		}

		// No mapped tokens were found in the string, or token and string queues are not of equal length.
		// The latter should not happen - token queue and string queue should be the same length.
		if ( empty( $token_queue ) || count( $token_queue ) !== count( $string_queue ) ) {
			return esc_html( $text );
		}

		// Construct the final string by escaping the string queue values and not escaping the token queue.
		$result = '';
		while ( ! empty( $token_queue ) ) {
			$result .= esc_html( array_shift( $string_queue ) ) . array_shift( $token_queue );
		}
		$result .= esc_html( $processed );

		return $result;
	}

	/**
	 * Returns an API-ready amount based on a currency.
	 *
	 * @param float  $amount   The base amount.
	 * @param string $currency The currency for the amount.
	 *
	 * @return int The amount in cents, or ±PHP_INT_MAX when it does not fit in an int.
	 */
	public static function prepare_amount( $amount, $currency = Currency_Code::UNITED_STATES_DOLLAR ): int {
		$conversion_rate = 100;

		if ( self::is_zero_decimal_currency( strtolower( $currency ) ) ) {
			$conversion_rate = 1;
		}

		$converted_amount = round( (float) $amount * $conversion_rate );

		// Casting a float outside the int range yields an arbitrary int. (float) PHP_INT_MAX is 2^63, hence >=.
		if ( abs( $converted_amount ) >= PHP_INT_MAX ) {
			return $converted_amount > 0 ? PHP_INT_MAX : -PHP_INT_MAX;
		}

		return (int) $converted_amount;
	}

	/**
	 * Interprets amount from Stripe API.
	 *
	 * @param int    $amount   The amount returned by Stripe API.
	 * @param string $currency The currency we get from Stripe API for the amount.
	 *
	 * @return float The interpreted amount.
	 */
	public static function interpret_stripe_amount( int $amount, string $currency = 'usd' ): float {
		$conversion_rate = 100;

		if ( self::is_zero_decimal_currency( $currency ) ) {
			$conversion_rate = 1;
		}

		return (float) $amount / $conversion_rate;
	}

	/**
	 * Interprets an exchange rate from the Stripe API.
	 *
	 * @param float  $exchange_rate        The exchange rate returned from the stripe API.
	 * @param string $presentment_currency The currency the customer was charged in.
	 * @param string $base_currency        The Stripe account currency.
	 * @return float
	 */
	public static function interpret_string_exchange_rate(
		float $exchange_rate,
		string $presentment_currency,
		string $base_currency
	): float {
		$is_presentment_currency_zero_decimal = self::is_zero_decimal_currency( strtolower( $presentment_currency ) );
		$is_base_currency_zero_decimal        = self::is_zero_decimal_currency( strtolower( $base_currency ) );

		if ( $is_presentment_currency_zero_decimal && ! $is_base_currency_zero_decimal ) {
			return $exchange_rate / 100;
		} elseif ( ! $is_presentment_currency_zero_decimal && $is_base_currency_zero_decimal ) {
			return $exchange_rate * 100;
		} else {
			return $exchange_rate;
		}
	}

	/**
	 * Check whether a given currency is in the list of zero-decimal currencies supported by Stripe.
	 *
	 * @param string $currency The currency code.
	 *
	 * @return bool
	 */
	public static function is_zero_decimal_currency( string $currency ): bool {
		if ( in_array( strtolower( $currency ), self::zero_decimal_currencies(), true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * List of currencies supported by Stripe, the amounts for which are already in the smallest unit.
	 * Sourced directly from https://stripe.com/docs/currencies#zero-decimal
	 *
	 * @return string[]
	 */
	public static function zero_decimal_currencies(): array {
		return [
			strtolower( Currency_Code::BURUNDIAN_FRANC ), // Burundian Franc.
			strtolower( Currency_Code::CHILEAN_PESO ), // Chilean Peso.
			strtolower( Currency_Code::DJIBOUTIAN_FRANC ), // Djiboutian Franc.
			strtolower( Currency_Code::GUINEAN_FRANC ), // Guinean Franc.
			strtolower( Currency_Code::JAPANESE_YEN ), // Japanese Yen.
			strtolower( Currency_Code::COMORIAN_FRANC ), // Comorian Franc.
			strtolower( Currency_Code::SOUTH_KOREAN_WON ), // South Korean Won.
			strtolower( Currency_Code::MALAGASY_ARIARY ), // Malagasy Ariary.
			strtolower( Currency_Code::PARAGUAYAN_GUARANI ), // Paraguayan Guaraní.
			strtolower( Currency_Code::RWANDAN_FRANC ), // Rwandan Franc.
			strtolower( Currency_Code::VIETNAMESE_DONG ), // Vietnamese Đồng.
			strtolower( Currency_Code::VANUATU_VATU ), // Vanuatu Vatu.
			strtolower( Currency_Code::CENTRAL_AFRICAN_CFA_FRANC ), // Central African CFA Franc.
			strtolower( Currency_Code::WEST_AFRICAN_CFA_FRANC ), // West African CFA Franc.
			strtolower( Currency_Code::CFP_FRANC ), // CFP Franc.
		];
	}

	/**
	 * Returns the number of decimals Stripe expects when billing the given currency.
	 *
	 * Returns 0 for true zero-decimal currencies (e.g. JPY) and 2 for everything else,
	 * including Stripe's special-case currencies (TWD, HUF, ISK, UGX) that are locally
	 * rendered without sub-units but still billed as two-decimal by Stripe.
	 *
	 * @param string $currency The currency code.
	 *
	 * @return int 0 or 2.
	 */
	public static function get_stripe_minor_unit_for_currency( string $currency ): int {
		return self::is_zero_decimal_currency( $currency ) ? 0 : 2;
	}

	/**
	 * List of countries enabled for Stripe platform account. See also this URL:
	 * https://woocommerce.com/document/woopayments/compatibility/countries/#supported-countries
	 *
	 * @return string[]
	 */
	public static function supported_countries(): array {
		return [
			Country_Code::UNITED_ARAB_EMIRATES => __( 'United Arab Emirates', 'woocommerce-payments' ),
			Country_Code::AUSTRIA              => __( 'Austria', 'woocommerce-payments' ),
			Country_Code::AUSTRALIA            => __( 'Australia', 'woocommerce-payments' ),
			Country_Code::BELGIUM              => __( 'Belgium', 'woocommerce-payments' ),
			Country_Code::BULGARIA             => __( 'Bulgaria', 'woocommerce-payments' ),
			Country_Code::CANADA               => __( 'Canada', 'woocommerce-payments' ),
			Country_Code::SWITZERLAND          => __( 'Switzerland', 'woocommerce-payments' ),
			Country_Code::CYPRUS               => __( 'Cyprus', 'woocommerce-payments' ),
			Country_Code::CZECHIA              => __( 'Czech Republic', 'woocommerce-payments' ),
			Country_Code::GERMANY              => __( 'Germany', 'woocommerce-payments' ),
			Country_Code::DENMARK              => __( 'Denmark', 'woocommerce-payments' ),
			Country_Code::ESTONIA              => __( 'Estonia', 'woocommerce-payments' ),
			Country_Code::FINLAND              => __( 'Finland', 'woocommerce-payments' ),
			Country_Code::SPAIN                => __( 'Spain', 'woocommerce-payments' ),
			Country_Code::FRANCE               => __( 'France', 'woocommerce-payments' ),
			Country_Code::CROATIA              => __( 'Croatia', 'woocommerce-payments' ),
			Country_Code::JAPAN                => __( 'Japan', 'woocommerce-payments' ),
			Country_Code::LUXEMBOURG           => __( 'Luxembourg', 'woocommerce-payments' ),
			Country_Code::UNITED_KINGDOM       => __( 'United Kingdom (UK)', 'woocommerce-payments' ),
			Country_Code::GREECE               => __( 'Greece', 'woocommerce-payments' ),
			Country_Code::HONG_KONG            => __( 'Hong Kong', 'woocommerce-payments' ),
			Country_Code::HUNGARY              => __( 'Hungary', 'woocommerce-payments' ),
			Country_Code::IRELAND              => __( 'Ireland', 'woocommerce-payments' ),
			Country_Code::ITALY                => __( 'Italy', 'woocommerce-payments' ),
			Country_Code::LITHUANIA            => __( 'Lithuania', 'woocommerce-payments' ),
			Country_Code::LATVIA               => __( 'Latvia', 'woocommerce-payments' ),
			Country_Code::MALTA                => __( 'Malta', 'woocommerce-payments' ),
			Country_Code::NETHERLANDS          => __( 'Netherlands', 'woocommerce-payments' ),
			Country_Code::NORWAY               => __( 'Norway', 'woocommerce-payments' ),
			Country_Code::NEW_ZEALAND          => __( 'New Zealand', 'woocommerce-payments' ),
			Country_Code::POLAND               => __( 'Poland', 'woocommerce-payments' ),
			Country_Code::PORTUGAL             => __( 'Portugal', 'woocommerce-payments' ),
			Country_Code::ROMANIA              => __( 'Romania', 'woocommerce-payments' ),
			Country_Code::SWEDEN               => __( 'Sweden', 'woocommerce-payments' ),
			Country_Code::SLOVENIA             => __( 'Slovenia', 'woocommerce-payments' ),
			Country_Code::SLOVAKIA             => __( 'Slovakia', 'woocommerce-payments' ),
			Country_Code::SINGAPORE            => __( 'Singapore', 'woocommerce-payments' ),
			Country_Code::UNITED_STATES        => __( 'United States (US)', 'woocommerce-payments' ),
			Country_Code::PUERTO_RICO          => __( 'Puerto Rico', 'woocommerce-payments' ),
		];
	}

	/**
	 * Returns the display name for a Stripe card brand.
	 *
	 * @param string $brand The card brand from Stripe.
	 * @return string The display name.
	 */
	public static function get_card_brand_display_name( string $brand ): string {
		$brand = strtolower( str_replace( '-', '_', $brand ) );

		$brand_display_names = [
			'cartes_bancaires' => __( 'Cartes Bancaires', 'woocommerce-payments' ),
			'cb'               => __( 'Cartes Bancaires', 'woocommerce-payments' ),
			'eftpos'           => __( 'eftpos', 'woocommerce-payments' ),
			'eftpos_au'        => __( 'eftpos', 'woocommerce-payments' ),
		];

		if ( isset( $brand_display_names[ $brand ] ) ) {
			return $brand_display_names[ $brand ];
		}

		return ucfirst( $brand );
	}

	/**
	 * Returns the terminal card brand asset name used for card artwork.
	 *
	 * @param string $brand The card brand from Stripe.
	 * @return string The asset name, without extension.
	 */
	public static function get_terminal_card_brand_asset_name( string $brand ): string {
		$brand = strtolower( str_replace( '-', '_', $brand ) );

		$brand_asset_names = [
			'cartes_bancaires' => 'cartes_bancaires',
			'cb'               => 'cartes_bancaires',
			'eftpos'           => 'eftpos_au',
			'eftpos_au'        => 'eftpos_au',
		];

		return $brand_asset_names[ $brand ] ?? '';
	}

	/**
	 * Returns the terminal card brand icon as a base64-encoded SVG for receipt CSS.
	 *
	 * @param string $brand The card brand from Stripe.
	 * @return string The base64-encoded SVG, or an empty string when unavailable.
	 */
	public static function get_terminal_card_brand_icon_base64( string $brand ): string {
		$asset_name = self::get_terminal_card_brand_asset_name( $brand );

		if ( '' === $asset_name ) {
			return '';
		}

		$asset_path = WCPAY_ABSPATH . "assets/images/cards/{$asset_name}.svg";

		if ( ! file_exists( $asset_path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return base64_encode( file_get_contents( $asset_path ) );
	}

	/**
	 * Returns the terminal card display brand for a card-present payment method.
	 *
	 * @param array $payment_method_details The card-present payment method details from Stripe.
	 * @return string The card network when it should take display priority, otherwise the card brand.
	 */
	public static function get_terminal_card_display_brand( array $payment_method_details ): string {
		$network = $payment_method_details['network'] ?? '';

		if ( '' !== self::get_terminal_card_brand_asset_name( $network ) ) {
			return $network;
		}

		return $payment_method_details['brand'] ?? '';
	}

	/**
	 * Returns the display name for a terminal card-present payment method.
	 *
	 * @param array $payment_method_details The card-present payment method details from Stripe.
	 * @return string The payment method display name.
	 */
	public static function get_terminal_card_display_name( array $payment_method_details ): string {
		return self::get_card_brand_display_name( self::get_terminal_card_display_brand( $payment_method_details ) );
	}

	/**
	 * Verifies whether a certain ZIP code is valid for the US, incl. 4-digit extensions.
	 *
	 * @param string $zip The ZIP code to verify.
	 * @return boolean
	 */
	public static function is_valid_us_zip_code( $zip ) {
		return ! empty( $zip ) && preg_match( '/^\d{5,5}(-\d{4,4})?$/', $zip );
	}

	/**
	 * Returns the charge_id for an "Order #" search term
	 * or all charge_ids for a "Subscription #" search term.
	 *
	 * @param string $term Search term.
	 *
	 * @return array The charge_id(s) for the order or subscription.
	 */
	public static function get_charge_ids_from_search_term( $term ) {
		$order_term = __( 'Order #', 'woocommerce-payments' );
		if ( substr( $term, 0, strlen( $order_term ) ) === $order_term ) {
			$term_parts = explode( $order_term, $term, 2 );
			$order_id   = isset( $term_parts[1] ) ? $term_parts[1] : '';
			$order      = wc_get_order( $order_id );
			if ( $order ) {
				return [ $order->get_meta( '_charge_id' ) ];
			}
		}

		$subscription_term = __( 'Subscription #', 'woocommerce-payments' );
		if ( function_exists( 'wcs_get_subscription' ) && substr( $term, 0, strlen( $subscription_term ) ) === $subscription_term ) {
			$term_parts      = explode( $subscription_term, $term, 2 );
			$subscription_id = isset( $term_parts[1] ) ? $term_parts[1] : '';
			$subscription    = wcs_get_subscription( $subscription_id );
			if ( $subscription ) {
				return array_map(
					function ( $order ) {
						return $order->get_meta( '_charge_id' );
					},
					$subscription->get_related_orders( 'all' )
				);
			}
		}

		return [];
	}

	/**
	 * Swaps "Order #" and "Subscription #" search terms with available charge_ids.
	 *
	 * @param array $search Raw search query terms.
	 *
	 * @return array Processed search strings.
	 */
	public static function map_search_orders_to_charge_ids( $search ) {
		// Map Order # and Subscription # terms to the actual charge IDs to be used in the server.
		$terms = [];
		foreach ( $search as $term ) {
			$charge_ids = self::get_charge_ids_from_search_term( $term );
			if ( ! empty( $charge_ids ) ) {
				foreach ( $charge_ids as $charge_id ) {
					$terms[] = $charge_id;
				}
			} else {
				$terms[] = $term;
			}
		}
		return $terms;
	}

	/**
	 * Redacts the provided array, removing the sensitive information, and limits its depth to LOG_MAX_RECURSION.
	 *
	 * @param object|array $input          The array to redact.
	 * @param array        $keys_to_redact The keys whose values need to be redacted.
	 * @param integer      $level          The current recursion level.
	 *
	 * @return string|array The redacted array.
	 */
	public static function redact_array( $input, array $keys_to_redact, int $level = 0 ) {
		if ( is_object( $input ) ) {
			// TODO: if we ever want to log objects, they could implement a method returning an array or a string.
			return get_class( $input ) . '()';
		}

		if ( ! is_array( $input ) ) {
			return $input;
		}

		if ( $level >= self::MAX_ARRAY_DEPTH ) {
			return '(recursion limit reached)';
		}

		$result = [];

		foreach ( $input as $key => $value ) {
			if ( in_array( $key, $keys_to_redact, true ) ) {
				$result[ $key ] = '(redacted)';
				continue;
			}

			$result[ $key ] = self::redact_array( $value, $keys_to_redact, $level + 1 );
		}

		return $result;
	}

	/**
	 * Apply a callback on every value in an array, regardless of the number of array dimensions.
	 *
	 * @param array    $input    The array to map.
	 * @param callable $callback The callback to apply.
	 *
	 * @return array The mapped array.
	 */
	public static function array_map_recursive( array $input, callable $callback ): array {
		foreach ( $input as $key => $value ) {
			if ( \is_array( $value ) ) {
				$value = self::array_map_recursive( $value, $callback );
			} else {
				$value = $callback( $value, $key, $input );
			}

			$input[ $key ] = $value;
		}

		return $input;
	}

	/**
	 * Filter a multidimensional array.
	 *
	 * It works just like array_filter, but it also filters multidimensional/nested arrays, regardless of depth.
	 *
	 * @see https://www.php.net/manual/en/function.array-filter.php
	 *
	 * @param array         $input    The array to filter.
	 * @param callable|null $callback Optional. The callback to apply.
	 *                                The callback should return true to keep the value, false otherwise.
	 *                                If no callback is provided, all non-truthy values will be removed.
	 *
	 * @return array The filtered array.
	 */
	public static function array_filter_recursive( array $input, ?callable $callback = null ): array {
		foreach ( $input as $key => &$value ) { // Mind the use of a reference.
			if ( \is_array( $value ) ) {
				$value = self::array_filter_recursive( $value, $callback );
				if ( ! $value ) {
					unset( $input[ $key ] );
				}
			} elseif ( ! is_null( $callback ) ) {
				if ( ! $callback( $value ) ) {
					unset( $input[ $key ] );
				}
			} elseif ( ! $value ) {
				unset( $input[ $key ] );
			}
		}
		unset( $value ); // Kill the reference to avoid memory leaks.

		return $input;
	}

	/**
	 * Merge arrays recursively like array_merge.
	 *
	 * This method merges any number of arrays recursively, replacing entries with string keys with values from latter arrays.
	 * If the entry or the next value to be assigned is an array, then it automagically treats both arguments as an array.
	 * Numeric entries are appended, not replaced, but only if they are unique.
	 * If the entry or the next value to be assigned is null, it will not overwrite non-null entries.
	 *
	 * Note that this does not work the same as array_merge_recursive:
	 * array_merge_recursive has a behavior that is not quite helpful, especially around overwriting values
	 * with the same string keys (it will not overwrite, but gather them in an array).
	 *
	 * @link http://www.php.net/manual/en/function.array-merge-recursive.php#96201 (initial source)
	 *
	 * @return array
	 */
	public static function array_merge_recursive_distinct(): array {
		$arrays = func_get_args();
		$base   = array_shift( $arrays );

		// Make sure the base is an array.
		if ( ! is_array( $base ) ) {
			$base = empty( $base ) ? [] : [ $base ];
		}

		foreach ( $arrays as $append ) {
			// Coerce single values to array.
			if ( ! is_array( $append ) ) {
				$append = [ $append ];
			}

			foreach ( $append as $key => $value ) {
				if ( ! array_key_exists( $key, $base ) && ! is_numeric( $key ) ) {
					$base[ $key ] = $value;
					continue;
				}

				// We include null values only when using string keys that don't exist in the base.
				// For the rest of the scenarios, null entries are ignored.
				if ( is_null( $value ) ) {
					continue;
				}

				if ( is_array( $value ) || ( array_key_exists( $key, $base ) && is_array( $base[ $key ] ) ) ) {
					if ( ! isset( $base[ $key ] ) ) {
						$base[ $key ] = [];
					}
					$base[ $key ] = self::array_merge_recursive_distinct( $base[ $key ], $value );
				} elseif ( is_numeric( $key ) ) {
					if ( ! in_array( $value, $base, true ) ) {
						$base[] = $value;
					}
				} else {
					$base[ $key ] = $value;
				}
			}
		}

		return $base;
	}

	/**
	 * Gets order intent currency from meta data or order currency.
	 *
	 * @param WC_Order $order The order whose intent currency we want to get.
	 *
	 * @return string The currency.
	 */
	public static function get_order_intent_currency( WC_Order $order ): string {
		$intent_currency = $order->get_meta( self::ORDER_INTENT_CURRENCY_META_KEY );
		if ( ! empty( $intent_currency ) ) {
			return $intent_currency;
		}
		return $order->get_currency();
	}

	/**
	 * Saves intent currency in order meta data.
	 *
	 * @param WC_Order $order The order whose intent currency we want to set.
	 * @param string   $currency The intent currency.
	 */
	public static function set_order_intent_currency( WC_Order $order, string $currency ) {
		$order->update_meta_data( self::ORDER_INTENT_CURRENCY_META_KEY, $currency );
	}

	/**
	 * Checks if the currently displayed page is the WooPayments
	 * settings page or a payment method settings page.
	 *
	 * @return bool
	 */
	public static function is_payments_settings_page(): bool {
		global $current_section, $current_tab;

		return (
			is_admin()
			&& $current_tab && $current_section
			&& 'checkout' === $current_tab
			&& 0 === strpos( $current_section, 'woocommerce_payments' )
		);
	}

	/**
	 * Checks if the currently displayed page is the WooPayments onboarding page.
	 *
	 * @return bool
	 */
	public static function is_onboarding_page(): bool {
		return (
			is_admin()
			&& isset( $_GET['page'] ) && 'wc-admin' === $_GET['page']  // phpcs:ignore WordPress.Security.NonceVerification
			&& isset( $_GET['path'] ) && '/payments/onboarding' === $_GET['path']  // phpcs:ignore WordPress.Security.NonceVerification
		);
	}

	/**
	 * Converts a locale to the closest supported by Stripe.js.
	 *
	 * Stripe.js supports only a subset of IETF language tags, if a country specific locale is not supported we use
	 * the default for that language (https://stripe.com/docs/js/appendix/supported_locales).
	 * If no match is found we return 'auto' so Stripe.js uses the browser locale.
	 *
	 * @param string $locale The locale to convert.
	 *
	 * @return string Closest locale supported by Stripe ('auto' if NONE)
	 */
	public static function convert_to_stripe_locale( string $locale ): string {
		// List copied from: https://stripe.com/docs/js/appendix/supported_locales.
		$supported = [
			'ar',     // Arabic.
			'bg',     // Bulgarian (Bulgaria).
			'cs',     // Czech (Czech Republic).
			'da',     // Danish.
			'de',     // German (Germany).
			'el',     // Greek (Greece).
			'en',     // English.
			'en-GB',  // English (United Kingdom).
			'es',     // Spanish (Spain).
			'es-419', // Spanish (Latin America).
			'et',     // Estonian (Estonia).
			'fi',     // Finnish (Finland).
			'fil',    // Filipino (Philippines).
			'fr',     // French (France).
			'fr-CA',  // French (Canada).
			'he',     // Hebrew (Israel).
			'hr',     // Croatian (Croatia).
			'hu',     // Hungarian (Hungary).
			'id',     // Indonesian (Indonesia).
			'it',     // Italian (Italy).
			'ja',     // Japanese (Japan).
			'ko',     // Korean (Korea).
			'lt',     // Lithuanian (Lithuania).
			'lv',     // Latvian (Latvia).
			'ms',     // Malay (Malaysia).
			'mt',     // Maltese (Malta).
			'nb',     // Norwegian Bokmål.
			'nl',     // Dutch (Netherlands).
			'pl',     // Polish (Poland).
			'pt-BR',  // Portuguese (Brazil).
			'pt',     // Portuguese (Brazil).
			'ro',     // Romanian (Romania).
			'ru',     // Russian (Russia).
			'sk',     // Slovak (Slovakia).
			'sl',     // Slovenian (Slovenia).
			'sv',     // Swedish (Sweden).
			'th',     // Thai (Thailand).
			'tr',     // Turkish (Turkey).
			'vi',     // Vietnamese (Vietnam).
			'zh',     // Chinese Simplified (China).
			'zh-HK',  // Chinese Traditional (Hong Kong).
			'zh-TW',  // Chinese Traditional (Taiwan).
		];

		// Stripe uses '-' instead of '_' (used in WordPress).
		$locale = str_replace( '_', '-', $locale );

		if ( in_array( $locale, $supported, true ) ) {
			return $locale;
		}

		// For the Latin America and Caribbean region Stripe uses the locale.
		// For now we only support Spanish (Spain) in the extension, if/when support for Latin America and the Caribbean
		// locales is added we will need to group all locales for 'UN M49' under 'es_419' (52 countries in total).
		// https://en.wikipedia.org/wiki/UN_M49.

		// Remove the country code and try with that.
		$base_locale = substr( $locale, 0, 2 );
		if ( in_array( $base_locale, $supported, true ) ) {
			return $base_locale;
		}

		// Return 'auto' so Stripe.js uses the browser locale.
		return 'auto';
	}

	/**
	 * Returns redacted customer-facing error messages for notices.
	 *
	 * This function tries to filter out API exceptions that should not be displayed to customers.
	 * Generally, only Stripe exceptions with type of `card_error` should be displayed.
	 * Other API errors should be redacted (https://stripe.com/docs/api/errors#errors-message).
	 *
	 * @param Exception $e                      Exception to get the message from.
	 * @param boolean   $blocked_by_fraud_rules Whether the payment was blocked by the fraud rules. Defaults to false.
	 *
	 * @return string
	 */
	public static function get_filtered_error_message( Exception $e, bool $blocked_by_fraud_rules = false ) {
		$error_message = method_exists( $e, 'getLocalizedMessage' ) ? $e->getLocalizedMessage() : $e->getMessage();

		// These notices can be shown when placing an order or adding a new payment method, so we aim for
		// more generic messages instead of specific order/payment messages when the API Exception is redacted.
		if ( $e instanceof Connection_Exception ) {
			$error_message = __( 'There was an error while processing this request. If you continue to see this notice, please contact the admin.', 'woocommerce-payments' );
		} elseif ( $e instanceof Amount_Too_Small_Exception ) {
			$minimum_amount = $e->get_minimum_amount();
			$currency       = $e->get_currency();

			// Cache the result.
			static::cache_minimum_amount( $currency, $minimum_amount );
			$interpreted_amount = self::interpret_stripe_amount( $minimum_amount, $currency );
			$price              = wc_price( $interpreted_amount, [ 'currency' => strtoupper( $currency ) ] );

			return sprintf(
				// translators: %s a formatted price.
				__(
					'The selected payment method requires a total amount of at least %s.',
					'woocommerce-payments'
				),
				wp_strip_all_tags( self::decode_html_entities( $price ) )
			);
		} elseif ( $e instanceof API_Exception && 'amount_too_large' === $e->get_error_code() ) {
			$error_message = $e->getMessage();
		} elseif ( $e instanceof API_Exception && 'wcpay_bad_request' === $e->get_error_code() ) {
			$error_message = __( 'We\'re not able to process this request. Please refresh the page and try again.', 'woocommerce-payments' );
		} elseif ( $e instanceof API_Exception && ! empty( $e->get_error_type() ) && 'card_error' !== $e->get_error_type() ) {
			$error_message = __( 'We\'re not able to process this request. Please refresh the page and try again.', 'woocommerce-payments' );
		} elseif ( $e instanceof API_Exception && 'card_error' === $e->get_error_type() && 'incorrect_zip' === $e->get_error_code() && ! $blocked_by_fraud_rules ) {
			$error_message = __( 'We couldn’t verify the postal code in your billing address. Make sure the information is current with your card issuing bank and try again.', 'woocommerce-payments' );
		} elseif ( $e instanceof API_Exception && 'card_error' === $e->get_error_type() ) {
			$localized_messages = self::get_localized_messages();
			$error_code         = $e->get_error_code();
			$decline_code       = $e->get_decline_code();

			if ( ! empty( $decline_code ) && isset( $localized_messages[ $decline_code ] ) ) {
				$error_message = sprintf(
					// translators: This is an error API response.
					_x( 'Error: %1$s', 'API error message to throw as Exception', 'woocommerce-payments' ),
					$localized_messages[ $decline_code ]
				);
			} elseif ( isset( $localized_messages[ $error_code ] ) ) {
				$error_message = sprintf(
					// translators: This is an error API response.
					_x( 'Error: %1$s', 'API error message to throw as Exception', 'woocommerce-payments' ),
					$localized_messages[ $error_code ]
				);
			}
		}

		return $error_message;
	}

	/**
	 * Returns an array of Stripe error codes mapped to translatable customer-facing messages.
	 *
	 * Error codes come from Stripe's API: https://docs.stripe.com/error-codes
	 * Messages use the woocommerce-payments text domain so they are translatable
	 * via standard WordPress translation tools.
	 *
	 * @return array<string, string> Map of error code/type to translated message.
	 */
	public static function get_localized_messages() {
		/**
		 * Filters the localized, customer-facing Stripe error messages.
		 *
		 * @since 10.7.0
		 *
		 * @param array<string, string> $messages Map of Stripe error code/type to translated message.
		 */
		return apply_filters(
			'wcpay_localized_messages',
			[
				'invalid_number'                        => __( 'The card number is not a valid credit card number.', 'woocommerce-payments' ),
				'invalid_expiry_month'                  => __( 'Your card\'s expiration month is invalid.', 'woocommerce-payments' ),
				'invalid_expiry_year'                   => __( 'Your card\'s expiration year is invalid.', 'woocommerce-payments' ),
				'invalid_cvc'                           => __( 'Your card\'s security code is invalid.', 'woocommerce-payments' ),
				'incorrect_number'                      => __( 'Your card number is incorrect.', 'woocommerce-payments' ),
				'incomplete_number'                     => __( 'Your card number is incomplete.', 'woocommerce-payments' ),
				'incomplete_cvc'                        => __( 'Your card\'s security code is incomplete.', 'woocommerce-payments' ),
				'incomplete_expiry'                     => __( 'Your card\'s expiration date is incomplete.', 'woocommerce-payments' ),
				'expired_card'                          => __( 'Your card has expired.', 'woocommerce-payments' ),
				'incorrect_cvc'                         => __( "Your card's security code is incorrect.", 'woocommerce-payments' ),
				'postal_code_invalid'                   => __( 'Invalid zip code, please correct and try again.', 'woocommerce-payments' ),
				'invalid_expiry_year_past'              => __( 'Your card\'s expiration year is in the past.', 'woocommerce-payments' ),
				'card_declined'                         => __( 'Your card was declined.', 'woocommerce-payments' ),
				'missing'                               => __( 'There is no card on a customer that is being charged.', 'woocommerce-payments' ),
				'processing_error'                      => __( 'An error occurred while processing your card. Try again in a little bit.', 'woocommerce-payments' ),
				'invalid_sofort_country'                => __( 'The billing country is not accepted by Sofort. Please try another country.', 'woocommerce-payments' ),
				'email_invalid'                         => __( 'Invalid email address, please correct and try again.', 'woocommerce-payments' ),
				'country_code_invalid'                  => __( 'Invalid country code, please try again with a valid country code.', 'woocommerce-payments' ),
				'tax_id_invalid'                        => __( 'Invalid Tax ID, please try again with a valid tax ID.', 'woocommerce-payments' ),
				'invalid_wallet_type'                   => __( 'Invalid wallet payment type, please try again or use an alternative method.', 'woocommerce-payments' ),
				'payment_intent_authentication_failure' => __( 'We are unable to authenticate your payment method. Please choose a different payment method and try again.', 'woocommerce-payments' ),
				'authentication_required'               => __( 'Your card was declined because additional authentication is required. Please contact your card issuer or try a different payment method.', 'woocommerce-payments' ),
				'insufficient_funds'                    => __( 'Your card has insufficient funds.', 'woocommerce-payments' ),
			]
		);
	}

	/**
	 * Returns the customer facing HTTP status codes for an exception.
	 *
	 * @param   Exception $e  Exception to get the HTTP status code for.
	 *
	 * @return  int
	 */
	public static function get_filtered_error_status_code( Exception $e ): int {
		$status_code = null;
		if ( $e instanceof API_Exception ) {
			$status_code = $e->get_http_code();
		}

		// Hosting companies might use the 402 status code to return a custom error page.
		// When 402 is returned by Stripe, let's return 400 instead.
		// The frontend doesn't make use of the status code.
		if ( 402 === $status_code ) {
			$status_code = 400;
		}

		return $status_code ?? 400;
	}

	/**
	 * Get the BNPL limits per currency for a specific payment method.
	 *
	 * Looks up the payment method definition via the registry and returns its
	 * declared currency limits. Returns an empty array if the id is not registered.
	 *
	 * @param string $payment_method The payment method id ('affirm', 'afterpay_clearpay', or 'klarna').
	 * @return array The BNPL limits per currency for the specified payment method.
	 */
	public static function get_bnpl_limits_per_currency( $payment_method ) {
		$registry    = PaymentMethodDefinitionRegistry::instance();
		$definitions = $registry->get_all_payment_method_definitions();

		if ( empty( $definitions ) ) {
			$registry->init();
			$definitions = $registry->get_all_payment_method_definitions();
		}

		$definition_class = $definitions[ $payment_method ] ?? null;
		if ( null === $definition_class ) {
			return [];
		}

		return $definition_class::get_limits_per_currency();
	}

	/**
	 * Get the selected BNPL methods whose account capability is active.
	 *
	 * @param WC_Payment_Gateway_WCPay $gateway WooPayments gateway.
	 * @return string[] Active BNPL payment method IDs.
	 */
	public static function get_active_bnpl_payment_method_ids( WC_Payment_Gateway_WCPay $gateway ): array {
		$enabled_bnpl_methods = array_intersect(
			$gateway->get_upe_enabled_payment_method_ids(),
			Payment_Method::BNPL_PAYMENT_METHODS
		);

		if ( [] === $enabled_bnpl_methods ) {
			return [];
		}

		$statuses           = $gateway->get_upe_enabled_payment_method_statuses();
		$capability_key_map = $gateway->get_payment_method_capability_key_map();

		return array_values(
			array_filter(
				$enabled_bnpl_methods,
				static function ( $payment_method_id ) use ( $statuses, $capability_key_map ) {
					$capability_key = $capability_key_map[ $payment_method_id ] ?? null;

					if ( null === $capability_key ) {
						return false;
					}

					return 'active' === ( $statuses[ $capability_key ]['status'] ?? null );
				}
			)
		);
	}

	/**
	 * Check if any BNPL method is available for a given country, currency, and price.
	 *
	 * @param array  $enabled_methods Array of enabled BNPL methods.
	 * @param string $country_code Country code.
	 * @param string $currency_code Currency code.
	 * @param float  $price Product price.
	 * @return bool True if any BNPL method is available, false otherwise.
	 */
	public static function is_any_bnpl_method_available( array $enabled_methods, string $country_code, string $currency_code, float $price ): bool {
		$price_in_cents = $price;

		foreach ( self::get_bnpl_amount_ranges( $enabled_methods, $country_code, $currency_code ) as $range ) {
			if ( $price_in_cents >= $range['min'] && $price_in_cents <= $range['max'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the amount ranges the given BNPL methods accept for a country and currency.
	 *
	 * A price is eligible for BNPL when any range holds it (see `is_any_bnpl_method_available()`).
	 * Methods without limits for the country and currency are left out.
	 *
	 * @param array  $enabled_methods Array of enabled BNPL methods.
	 * @param string $country_code    Country code.
	 * @param string $currency_code   Currency code.
	 * @return array<int, array{min:int, max:int}> The ranges, in the smallest currency unit.
	 */
	public static function get_bnpl_amount_ranges( array $enabled_methods, string $country_code, string $currency_code ): array {
		$ranges = [];

		foreach ( $enabled_methods as $method ) {
			$limits = self::get_bnpl_limits_per_currency( $method );

			if ( isset( $limits[ $currency_code ][ $country_code ] ) ) {
				$ranges[] = [
					'min' => $limits[ $currency_code ][ $country_code ]['min'],
					'max' => $limits[ $currency_code ][ $country_code ]['max'],
				];
			}
		}

		return $ranges;
	}

	/**
	 * Check if any BNPL method is available for a given country.
	 *
	 * @param array  $enabled_methods Array of enabled BNPL methods.
	 * @param string $country_code Country code.
	 * @param string $currency_code Currency code.
	 * @return bool True if any BNPL method is available, false otherwise.
	 */
	public static function is_any_bnpl_supporting_country( array $enabled_methods, string $country_code, string $currency_code ): bool {
		return [] !== self::get_bnpl_amount_ranges( $enabled_methods, $country_code, $currency_code );
	}

	/**
	 * Saves the minimum amount required for transactions in a given currency.
	 *
	 * @param string $currency The currency.
	 * @param int    $amount   The minimum amount.
	 */
	public static function cache_minimum_amount( $currency, $amount ) {
		set_transient( 'wcpay_minimum_amount_' . strtolower( $currency ), $amount, DAY_IN_SECONDS );
	}

	/**
	 * Checks if there is a minimum amount required for transactions in a given currency.
	 *
	 * @param string $currency The currency to check for.
	 *
	 * @return int|null Either the minimum amount, or `null` if not available.
	 */
	public static function get_cached_minimum_amount( $currency ) {
		$cached = get_transient( 'wcpay_minimum_amount_' . strtolower( $currency ) );
		return (int) $cached ? (int) $cached : null;
	}

	/**
	 * Check if order is locked for payment processing
	 *
	 * @param WC_Order $order  The order that is being paid.
	 * @param string   $intent_id The id of the intent that is being processed.
	 * @return bool    A flag that indicates whether the order is already locked.
	 */
	public static function is_order_locked( $order, $intent_id = null ) {
		$order_id       = $order->get_id();
		$transient_name = 'wcpay_processing_intent_' . $order_id;
		$processing     = get_transient( $transient_name );

		// Block the process if the same intent is already being handled.
		return ( '-1' === $processing || ( isset( $intent_id ) && $processing === $intent_id ) );
	}

	/**
	 * Lock an order for payment intent processing for 5 minutes.
	 *
	 * @param WC_Order $order  The order that is being paid.
	 * @param string   $intent_id The id of the intent that is being processed.
	 * @return void
	 */
	public static function lock_order_payment( $order, $intent_id = null ) {
		$order_id       = $order->get_id();
		$transient_name = 'wcpay_processing_intent_' . $order_id;

		set_transient( $transient_name, empty( $intent_id ) ? '-1' : $intent_id, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Unlocks an order for processing by payment intents.
	 *
	 * @param WC_Order $order The order that is being unlocked.
	 */
	public static function unlock_order_payment( $order ) {
		$order_id = $order->get_id();
		delete_transient( 'wcpay_processing_intent_' . $order_id );
	}

	/**
	 * Returns the correct id to be used on the transaction URL
	 * The primary ID is prioritized and it fallbacks to the fallback ID
	 *
	 * @param string $primary_id  Usually the Payment Intent ID, but can be an order ID.
	 * @param string $fallback_id Usually the Charge ID.
	 *
	 * @return string
	 */
	public static function get_transaction_url_id( $primary_id, $fallback_id ) {
		return ! empty( $primary_id ) ? $primary_id : $fallback_id;
	}

	/**
	 * Composes url for transaction details page.
	 *
	 * @param string $primary_id  Usually the Payment Intent ID, but can be an order ID.
	 * @param string $fallback_id Usually the Charge ID.
	 * @param array  $query_args  Optional additonal query args to append to the URL.
	 *
	 * @return string Transaction details page url.
	 */
	public static function compose_transaction_url( $primary_id, $fallback_id, $query_args = [] ) {
		if ( empty( $fallback_id ) && empty( $primary_id ) ) {
			return '';
		}

		if ( strpos( $primary_id, 'seti_' ) !== false ) {
			return '';
		}

		return add_query_arg( // nosemgrep: audit.php.wp.security.xss.query-arg -- server generated url is passed in.
			array_merge(
				[
					'page' => 'wc-admin',
					'path' => rawurlencode( '/payments/transactions/details' ),
					'id'   => self::get_transaction_url_id( $primary_id, $fallback_id ),
				],
				$query_args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Retrieve last WC refund from order ID.
	 *
	 * @param int $order_id WC Order ID.
	 *
	 * @return null|WC_Order_Refund
	 */
	public static function get_last_refund_from_order_id( $order_id ) {
		$wc_refunds = wc_get_orders(
			[
				'type'    => 'shop_order_refund',
				'parent'  => $order_id,
				'limit'   => 1,
				'orderby' => 'ID',
				'order'   => 'DESC',
			]
		);

		if ( is_array( $wc_refunds ) && ! empty( $wc_refunds ) && is_a( $wc_refunds[0], WC_Order_Refund::class ) ) {
			return $wc_refunds[0];
		}

		return null;
	}

	/**
	 * Helper function to check whether to show default new onboarding flow or as an exception disable it (if specific constant is set) .
	 *
	 * @deprecated 9.8.0 There is no longer an optional "new" onboarding flow, so this method is no longer needed.
	 *
	 * @return boolean
	 */
	public static function should_use_new_onboarding_flow(): bool {
		/**
		 * Filters whether the new onboarding flow should be disabled.
		 *
		 * @since 8.1.0
		 *
		 * @param bool $disabled Whether the new onboarding flow is disabled.
		 */
		if ( apply_filters( 'wcpay_disable_new_onboarding', defined( 'WCPAY_DISABLE_NEW_ONBOARDING' ) && WCPAY_DISABLE_NEW_ONBOARDING ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Checks whether the Force disconnected option is enabled.
	 *
	 * @return bool
	 */
	public static function force_disconnected_enabled(): bool {
		return '1' === get_option( self::FORCE_DISCONNECTED_FLAG_NAME, '0' );
	}

	/**
	 * Return the currency format based on the symbol position.
	 * Similar to get_woocommerce_price_format but with an input.
	 *
	 * @param string $currency_pos currency symbol position.
	 *
	 * @return string The currency format.
	 */
	public static function get_woocommerce_price_format( string $currency_pos ): string {
		$default_left = '%1$s%2$s';

		switch ( $currency_pos ) {
			case 'left':
				return $default_left;
			case 'right':
				return '%2$s%1$s';
			case 'left_space':
				return '%1$s %2$s';
			case 'right_space':
				return '%2$s %1$s';
			default:
				return $default_left;
		}
	}

	/**
	 * Transform the currency format returned from localization service into
	 * the format that can be used by wc_price
	 *
	 * @param string $currency the currency code.
	 *
	 * @return array The currency format.
	 */
	public static function get_currency_format_for_wc_price( string $currency ): array {
		$currency = strtoupper( $currency );

		$currency_data = WC_Payments::get_localization_service()->get_currency_format( $currency );

		$currency_format_for_wc_price = [];
		foreach ( $currency_data as $key => $format ) {
			switch ( $key ) {
				case 'thousand_sep':
					$currency_format_for_wc_price['thousand_separator'] = $format;
					break;
				case 'decimal_sep':
					$currency_format_for_wc_price['decimal_separator'] = $format;
					break;
				case 'num_decimals':
					$currency_format_for_wc_price['decimals'] = $format;
					break;
				case 'currency_pos':
					$currency_format_for_wc_price['price_format'] = self::get_woocommerce_price_format( $format );
					break;
			}
		}
		$currency_format_for_wc_price['currency'] = $currency;

		return $currency_format_for_wc_price;
	}

	/**
	 * Format an amount according to the given currency format.
	 *
	 * @param  float  $amount   Amount to format.
	 * @param  string $currency 3-letter currency code.
	 *
	 * @return string
	 */
	public static function format_currency( float $amount, string $currency ): string {
		$currency = strtoupper( $currency );

		$formatted = self::decode_html_entities(
			wp_strip_all_tags(
				wc_price(
					$amount,
					self::get_currency_format_for_wc_price( $currency )
				)
			)
		);

		return $formatted;
	}

	/**
	 * Format amount according to the given currency with the currency code in the right.
	 *
	 * @param  float  $amount          Amount.
	 * @param  string $currency       3-letter currency code.
	 * @param  bool   $skip_symbol      Optional. If true, trims off the short currency symbol. Default false.
	 * @param  array  $currency_format Optional. Additional currency format for wc_price.
	 *
	 * @return string Formatted currency representation
	 */
	public static function format_explicit_currency(
		float $amount,
		string $currency,
		bool $skip_symbol = false,
		array $currency_format = []
	): string {
		$currency = strtoupper( $currency );

		$formatted_amount = wc_price(
			$amount,
			wp_parse_args( $currency_format, self::get_currency_format_for_wc_price( $currency ) )
		);

		$formatted_amount = self::decode_html_entities( wp_strip_all_tags( $formatted_amount ) );

		if ( $skip_symbol ) {
			$formatted_amount = preg_replace( '/[^0-9,\.]+/', '', $formatted_amount );
		}

		if ( false === strpos( $formatted_amount, $currency ) ) {
			return $formatted_amount . ' ' . $currency;
		}

		return $formatted_amount;
	}

	/**
	 * Checks if the HPOS order tables are being used.
	 *
	 * @return bool True if HPOS tables are enabled and being used.
	 */
	public static function is_hpos_tables_usage_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Script dependencies every WooPayments bundle gets on this WordPress version, on top of its own.
	 *
	 * The bundles call `Object.hasOwn()` (in their webpack runtime) and `Array.prototype.at()`, which browsers
	 * released before 2022 lack. Up to WordPress 6.3, `wp-polyfill` adds them to those browsers. From 6.4 it holds
	 * nothing the bundles use, so they don't depend on it.
	 *
	 * Once WooPayments requires WordPress 6.4 or newer, this always returns an empty array: deprecate it then, and
	 * drop its calls from the two `register_script_with_dependencies()` methods.
	 *
	 * @return string[] Script handles.
	 */
	public static function get_bundle_polyfill_dependencies(): array {
		return version_compare( get_bloginfo( 'version' ), '6.4', '<' ) ? [ 'wp-polyfill' ] : [];
	}

	/**
	 * Get the core request class name as WordPress 6.2 introduces a breaking namespace change.
	 *
	 * @see https://github.com/WordPress/wordpress-develop/commit/d7dd42d72fe5b10460072e7c78d36c130857e427
	 *
	 * @return string The request class name.
	 */
	public static function get_wpcore_request_class(): string {
		return version_compare( get_bloginfo( 'version' ), '6.2', '>=' )
			? '\\WpOrg\\Requests\\Requests'
			: '\\Requests';
	}

	/**
	 * Returns a merchant-friendly description of the dispute reason.
	 *
	 * This mapping is duplicated in client/disputes/strings.ts and on Server.
	 *
	 * @param string $reason The dispute reason.
	 *
	 * @return string
	 */
	public static function get_dispute_reason_description( string $reason ): string {
		switch ( $reason ) {
			case 'bank_cannot_process':
				return __( 'Bank cannot process', 'woocommerce-payments' );
			case 'check_returned':
				return __( 'Check returned', 'woocommerce-payments' );
			case 'credit_not_processed':
				return __( 'Credit not processed', 'woocommerce-payments' );
			case 'customer_initiated':
				return __( 'Customer initiated', 'woocommerce-payments' );
			case 'debit_not_authorized':
				return __( 'Debit not authorized', 'woocommerce-payments' );
			case 'duplicate':
				return __( 'Duplicate', 'woocommerce-payments' );
			case 'fraudulent':
				return __( 'Transaction unauthorized', 'woocommerce-payments' );
			case 'incorrect_account_details':
				return __( 'Incorrect account details', 'woocommerce-payments' );
			case 'insufficient_funds':
				return __( 'Insufficient funds', 'woocommerce-payments' );
			case 'product_not_received':
				return __( 'Product not received', 'woocommerce-payments' );
			case 'product_unacceptable':
				return __( 'Product unacceptable', 'woocommerce-payments' );
			case 'subscription_canceled':
				return __( 'Subscription canceled', 'woocommerce-payments' );
			case 'unrecognized':
				return __( 'Unrecognized', 'woocommerce-payments' );
			case 'noncompliant':
				return __( 'Non-compliant', 'woocommerce-payments' );
			default:
			case 'general':
				return __( 'General', 'woocommerce-payments' );
		}
	}

	/**
	 * Returns a merchant-friendly description of an early fraud warning fraud type.
	 *
	 * This mapping is duplicated in client/payment-details/timeline/mappings.ts.
	 *
	 * @param string $fraud_type The fraud type reported by the card network.
	 *
	 * @return string The description, or an empty string for unknown fraud types.
	 */
	public static function get_early_fraud_warning_fraud_type_description( string $fraud_type ): string {
		switch ( $fraud_type ) {
			case 'card_never_received':
				return __( 'Card never received', 'woocommerce-payments' );
			case 'fraudulent_card_application':
				return __( 'Fraudulent card application', 'woocommerce-payments' );
			case 'made_with_counterfeit_card':
				return __( 'Made with counterfeit card', 'woocommerce-payments' );
			case 'made_with_lost_card':
				return __( 'Made with lost card', 'woocommerce-payments' );
			case 'made_with_stolen_card':
				return __( 'Made with stolen card', 'woocommerce-payments' );
			case 'misc':
				return __( 'Other', 'woocommerce-payments' );
			case 'unauthorized_use_of_card':
				return __( 'Unauthorized use of card', 'woocommerce-payments' );
			default:
				return '';
		}
	}

	/**
	 * Register a style for use.
	 *
	 * @uses   wp_register_style()
	 * @param  string   $handle  Name of the stylesheet. Should be unique.
	 * @param  string   $path    Full URL of the stylesheet, or path of the stylesheet relative to the WordPress root directory.
	 * @param  string[] $deps    An array of registered stylesheet handles this stylesheet depends on.
	 * @param  string   $version String specifying stylesheet version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  string   $media   The media for which this stylesheet has been defined. Accepts media types like 'all', 'print' and 'screen', or media queries like '(orientation: portrait)' and '(max-width: 640px)'.
	 * @param  boolean  $has_rtl If has RTL version to load too.
	 */
	public static function register_style( $handle, $path, $deps = [], $version = WC_VERSION, $media = 'all', $has_rtl = true ) {
		wp_register_style( $handle, $path, $deps, $version, $media );

		if ( $has_rtl ) {
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}


	/**
	 * Register and enqueue a styles for use.
	 *
	 * @uses   wp_enqueue_style()
	 * @param  string   $handle  Name of the stylesheet. Should be unique.
	 * @param  string   $path    Full URL of the stylesheet, or path of the stylesheet relative to the WordPress root directory.
	 * @param  string[] $deps    An array of registered stylesheet handles this stylesheet depends on.
	 * @param  string   $version String specifying stylesheet version number, if it has one, which is added to the URL as a query string for cache busting purposes. If version is set to false, a version number is automatically added equal to current installed WordPress version. If set to null, no version is added.
	 * @param  string   $media   The media for which this stylesheet has been defined. Accepts media types like 'all', 'print' and 'screen', or media queries like '(orientation: portrait)' and '(max-width: 640px)'.
	 * @param  boolean  $has_rtl If has RTL version to load too.
	 */
	public static function enqueue_style( $handle, $path = '', $deps = [], $version = WC_VERSION, $media = 'all', $has_rtl = true ) {
		if ( '' !== $path ) {
			self::register_style( $handle, $path, $deps, $version, $media, $has_rtl );
		}
		wp_enqueue_style( $handle );
	}

	/**
	 * Returns the Stripe.js URL to load, which depends on the Dahlia feature flag.
	 *
	 * @return string
	 */
	public static function get_stripe_js_url(): string {
		return WC_Payments_Features::is_stripe_js_dahlia_enabled()
			? 'https://js.stripe.com/dahlia/stripe.js'
			: 'https://js.stripe.com/v3/';
	}

	/**
	 * Registers Stripe.js under the `stripe` handle.
	 *
	 * The WooCommerce Stripe Gateway registers Stripe.js under the same handle, so a store running both
	 * plugins only loads it once, from whichever plugin registers first. With the Dahlia flag on, the URL
	 * and the (empty) version match what that plugin registers, so either way the page gets the same tag.
	 *
	 * The origin check's off switch rides on the handle as an inline flag, so it reaches every page
	 * that loads Stripe.js whichever plugin registered it.
	 */
	public static function register_stripe_js() {
		wp_register_script(
			'stripe',
			self::get_stripe_js_url(),
			[],
			WC_Payments_Features::is_stripe_js_dahlia_enabled() ? null : '3.0',
			true
		);

		// The same callable is added once, however many times the handle is registered on a request.
		add_filter( 'wp_script_attributes', [ __CLASS__, 'maybe_load_stripe_js_async' ] );

		/**
		 * Filters whether checkout verifies that Stripe.js was served from js.stripe.com.
		 *
		 * Return false when a script optimizer rewrites the Stripe.js tag and the check blocks checkout.
		 *
		 * @since 11.4.0
		 *
		 * @param bool $enforce Whether to enforce the check. Default true.
		 */
		$enforce = apply_filters( 'wcpay_enforce_stripe_js_origin', true );

		// Only a strict false turns the check off, so a callback returning nothing leaves it on.
		if ( false !== $enforce ) {
			return;
		}

		// Checkout, blocks and express checkout all register the handle on one request.
		$flag   = 'window.wcpayStripeJsOriginCheckDisabled = true;';
		$before = wp_scripts()->get_data( 'stripe', 'before' );
		if ( is_array( $before ) && in_array( $flag, $before, true ) ) {
			return;
		}

		wp_add_inline_script( 'stripe', $flag, 'before' );
	}

	/**
	 * Adds `async` to the Stripe.js tag when only WooPayments bundles that wait for it need it.
	 *
	 * Stripe.js is a parser-blocking footer script, so the page's DOMContentLoaded (and, on product
	 * pages, the gallery WooCommerce reveals then) waits for it to download and run. Our checkout,
	 * express checkout, pay-later message and cart block bundles wait for `window.Stripe` themselves, so
	 * they don't need that. Code that reads `window.Stripe` as soon as it runs, on DOMContentLoaded or in
	 * a jQuery ready callback, can find it undefined with `async`, so the tag only changes when
	 * stripe_js_dependents_wait_for_it() says nothing else relies on it.
	 *
	 * The pay for order and add payment method pages keep the blocking tag. A payment that needs 3D Secure
	 * reloads them with the challenge in the URL fragment, which checkout removes at once, because it holds
	 * the client secret. With a late Stripe.js, another reload before the challenge opens would lose it.
	 *
	 * WordPress passes enqueued tags through `wp_script_attributes` from version 6.4. On 6.0 to 6.3 the
	 * filter never sees the tag, so Stripe.js stays parser-blocking there, as before.
	 *
	 * @param array|mixed $attributes The script tag's attributes.
	 *
	 * @return array|mixed The attributes, with `async` added to the Stripe.js tag when it is safe.
	 */
	public static function maybe_load_stripe_js_async( $attributes ) {
		if (
			! is_array( $attributes )
			|| 'stripe-js' !== ( $attributes['id'] ?? null )
			|| ! empty( $attributes['defer'] )
			|| is_checkout_pay_page()
			|| is_add_payment_method_page()
		) {
			return $attributes;
		}

		/**
		 * Filters whether Stripe.js may load with `async` when only WooPayments scripts that wait for it need it.
		 *
		 * With `async`, `window.Stripe` can still be undefined when DOMContentLoaded and jQuery ready
		 * callbacks run. Return false when custom code reads it then, or as soon as the code runs,
		 * without declaring the `stripe` handle as a dependency. Dependents are checked when the Stripe.js
		 * tag prints, so a script enqueued after that, for example after an early `wp_print_scripts()`
		 * call, counts as undeclared. Only `true` allows `async`.
		 *
		 * @since 11.5.0
		 *
		 * @param bool $async Whether Stripe.js may load asynchronously. Default true.
		 */
		if ( true !== apply_filters( 'wcpay_stripe_js_async', true ) ) {
			return $attributes;
		}

		if ( self::stripe_js_dependents_wait_for_it() ) {
			$attributes['async'] = true;
		}

		return $attributes;
	}

	/**
	 * Whether Stripe.js is on the page only for scripts that wait for `window.Stripe`.
	 *
	 * True when `stripe` is not enqueued by name, carries no loading strategy and no inline `after`
	 * script, and every enqueued script that depends on it, directly or through other handles, waits for
	 * it, with at least one WooPayments bundle depending on it directly.
	 *
	 * @return bool
	 */
	private static function stripe_js_dependents_wait_for_it(): bool {
		$scripts = wp_scripts();

		// WooPayments never enqueues `stripe` by name, so whoever did may need it before the page is parsed.
		if ( in_array( 'stripe', $scripts->queue, true ) ) {
			return false;
		}

		// Another plugin registered it with its own strategy: WordPress decides how that tag loads.
		if ( ! empty( $scripts->get_data( 'stripe', 'strategy' ) ) || ! empty( $scripts->get_data( 'stripe', 'after' ) ) ) {
			return false;
		}

		// WooPayments bundles: they reach Stripe through WCPayAPI, which waits for it. WooPayments adds no
		// inline script to them, so one before or after them comes from other code that may read `window.Stripe`.
		$woopayments_handles = [
			'wcpay-upe-checkout',
			'WCPAY_BLOCKS_CHECKOUT',
			'WCPAY_EXPRESS_CHECKOUT_ECE',
			'WCPAY_BNPL_SITE_MESSAGING',
			'WCPAY_BNPL_CART_BLOCK',
		];

		// WooCommerce's cart block depends on every active payment method's script, so it reaches Stripe.js
		// only through ours. WooCommerce adds its own translations before it, so only an inline `after` script
		// counts there. The checkout block is left out on purpose: its payment form waits for Stripe.js (the
		// express check runs first), and an `async` Stripe.js arrives later there, delaying the card form.
		$woocommerce_handles = [ 'wc-cart-block-frontend' ];

		$waiting = [];
		$pending = [ 'stripe' ];
		while ( $pending ) {
			$handle = array_shift( $pending );
			foreach ( $scripts->registered as $dependent => $script ) {
				if ( isset( $waiting[ $dependent ] ) || ! in_array( $handle, (array) $script->deps, true ) ) {
					continue;
				}

				// A script printed by handle (`wp_print_scripts( 'handle' )`) is never enqueued, only due to print.
				if ( ! $scripts->query( $dependent, 'enqueued' ) && ! in_array( $dependent, $scripts->to_do, true ) ) {
					continue;
				}

				if ( in_array( $dependent, $woopayments_handles, true ) ) {
					$inline_positions = [ 'before', 'after' ];
				} elseif ( 'stripe' !== $handle && in_array( $dependent, $woocommerce_handles, true ) ) {
					$inline_positions = [ 'after' ];
				} else {
					return false;
				}

				foreach ( $inline_positions as $position ) {
					if ( ! empty( $scripts->get_data( $dependent, $position ) ) ) {
						return false;
					}
				}

				$waiting[ $dependent ] = true;
				$pending[]             = $dependent;
			}
		}

		// Printed with nothing depending on it (`wp_print_scripts( 'stripe' )`): it is there for someone else.
		return ! empty( $waiting );
	}

	/**
	 * Returns the order the current pay-for-order request is allowed to read, if any.
	 *
	 * The `pay_for_order` capability cannot gate an order on its own: WooCommerce grants it to
	 * everyone, logged out included, for any order without a customer. Only the key from the
	 * payment link proves the visitor was sent this one. See wc_customer_has_capability().
	 *
	 * @return WC_Order|null Null when the request is not allowed to read an order.
	 */
	public static function get_authorized_order_from_payment_link(): ?WC_Order {
		// Not get_query_var(): a secondary WP_Query left unreset would hide the routed request's
		// own order. `??` because $wp is unset off a routed request, e.g. cron and WP-CLI.
		global $wp;

		// WooCommerce reads `?order-pay=` on every page, but only its pay page checks who may see the order.
		// Adding a payment method never pays one. Not is_add_payment_method_page(): any page with
		// the My Account shortcode renders that form.
		if ( is_wc_endpoint_url( 'add-payment-method' ) ) {
			return null;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the order key from a public pay-for-order link, not processing a form submission.
		$key = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return self::get_authorized_pay_for_order( $wp->query_vars['order-pay'] ?? 0, $key );
	}

	/**
	 * Returns the order a caller may pay, given the order ID and key from its payment link.
	 *
	 * For requests that carry the payment link's order ID and key in their own parameters
	 * rather than in the routed URL. See get_authorized_order_from_payment_link() for why
	 * the key is required.
	 *
	 * @param mixed $order_id The order ID from the payment link.
	 * @param mixed $key      The order key from the payment link.
	 *
	 * @return WC_Order|null Null when the caller may not pay that order.
	 */
	public static function get_authorized_pay_for_order( $order_id, $key ): ?WC_Order {
		// key_is_valid() fatals on anything but a string, and ?key[]=x arrives as an array.
		if ( ! is_string( $key ) ) {
			return null;
		}

		$order = wc_get_order( absint( $order_id ) );

		// The ID comes from the caller, so it can resolve to a refund, which has no order key.
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		if ( ! $order->key_is_valid( $key ) ) {
			return null;
		}

		return current_user_can( 'pay_for_order', $order->get_id() ) ? $order : null;
	}

	/**
	 * Whether the visitor may see the billing details and total of an order they hold the payment link for.
	 *
	 * Follows WooCommerce's pay page, which shows a guest order's pay form without asking for
	 * the email in the first minutes after the order is created, or when the merchant turns email
	 * verification off. Its order-received page shows the billing details under the same rule.
	 * Orders that no longer need payment get no pay form, so no details.
	 *
	 * @param WC_Order    $order          The order, already authorized by its key.
	 * @param string|null $supplied_email The email the visitor proved on WooCommerce's verify form, if any.
	 * @param bool        $if_unchecked   The answer when WooCommerce's email check is missing (before 8.6) or fails.
	 *
	 * @return bool
	 */
	public static function may_see_order_billing_details( WC_Order $order, ?string $supplied_email = null, bool $if_unchecked = false ): bool {
		if ( current_user_can( 'read_private_shop_orders' ) ) {
			return true;
		}

		if ( 0 !== get_current_user_id() && $order->get_customer_id() === get_current_user_id() ) {
			return true;
		}

		if ( ! $order->needs_payment() ) {
			return false;
		}

		try {
			// WooCommerce 8.6+.
			return ! \Automattic\WooCommerce\Internal\Utilities\Users::should_user_verify_order_email( $order->get_id(), $supplied_email, 'order-pay' );
		} catch ( \Throwable $e ) {
			// Users is internal to WooCommerce and may change, and its filters run third-party code.
			return $if_unchecked;
		}
	}

	/**
	 * The email posted from WooCommerce's verify-email form, which shows the pay form on the same request.
	 *
	 * @return string|null Null when the request isn't a submission of that form.
	 */
	public static function get_email_from_verify_form(): ?string {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is only compared, the email is sanitized below.
		$nonce        = wp_unslash( $_POST['check_submission'] ?? '' );
		$posted_email = wp_unslash( $_POST['email'] ?? '' );
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! is_string( $nonce ) ) {
			return null;
		}

		if ( ! is_string( $posted_email ) ) {
			return null;
		}

		if ( ! wp_verify_nonce( $nonce, 'wc_verify_email' ) ) {
			return null;
		}

		return sanitize_email( $posted_email );
	}

	/**
	 * Check if the current page is the cart page.
	 *
	 * @return bool True if the current page is the cart page, false otherwise.
	 */
	public static function is_cart_page(): bool {
		return is_cart() || has_block( 'woocommerce/cart' );
	}

	/**
	 * Determine if the current page is a cart block.
	 *
	 * @return bool True if the current page is a cart block, false otherwise.
	 */
	public static function is_cart_block(): bool {
		return has_block( 'woocommerce/cart' );
	}

	/**
	 * Whether the Checkout block renders the form. It checks the configured endpoint slugs,
	 * while the classic shortcode checks the original query keys even after a rename.
	 *
	 * Internal to WooPayments: other code shouldn't rely on it, and it may change.
	 *
	 * @return bool
	 */
	public static function is_checkout_block_form(): bool {
		return has_block( 'woocommerce/checkout' ) && ! is_wc_endpoint_url( 'order-pay' ) && ! is_wc_endpoint_url( 'order-received' );
	}

	/**
	 * Whether WooPayments may hold back the checkout scripts and styles that only serve a payment form: true on the
	 * order-received endpoint, unless order-pay is also in the request or the Checkout block shows its form (the old
	 * `order-received` key after a slug rename). With order-pay the assets still load, as before: the shortcode checkout
	 * gives order-pay priority and can show the payment form, while a block theme shows the order confirmation.
	 *
	 * Internal to WooPayments: not a page-type check for other code, and it may change with the assets it gates.
	 * (Not tagged `@internal`: for a class in the global namespace, PHPStan then rejects every caller outside it.)
	 *
	 * @return bool
	 */
	public static function is_order_receipt_page(): bool {
		global $wp;

		// Starts from WooCommerce's own test, without its `woocommerce_is_order_received_page` filter: plugins that show
		// the checkout form elsewhere return true from it on that form, which needs these assets.
		$checkout_page_id = wc_get_page_id( 'checkout' );

		if ( $checkout_page_id <= 0 ) {
			return false;
		}

		if ( ! is_page( $checkout_page_id ) ) {
			return false;
		}

		if ( ! isset( $wp->query_vars['order-received'] ) ) {
			return false;
		}

		if ( is_checkout_pay_page() ) {
			return false;
		}

		return ! self::is_checkout_block_form();
	}

	/**
	 * Determine if the request that's currently being processed is a Store API request.
	 *
	 * @return bool True if request is a Store API request, false otherwise.
	 */
	public static function is_store_api_request(): bool {
		// @TODO We should move to a more robust way of getting to the route, like WC is doing in the StoreAPI library. https://github.com/woocommerce/woocommerce/blob/9ac48232a944baa2dbfaa7dd47edf9027cca9519/plugins/woocommerce/src/StoreApi/Authentication.php#L15-L15
		if ( isset( $_REQUEST['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$rest_route = sanitize_text_field( $_REQUEST['rest_route'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.NonceVerification
		} else {
			$rest_route = self::extract_rest_route_from_url();
		}

		// Bail early if the rest route is empty.
		if ( empty( $rest_route ) ) {
			return false;
		}

		return self::is_store_api_route( $rest_route );
	}

	/**
	 * Whether a REST route is one of the Store API routes in STORE_API_ROUTE_PATTERNS.
	 *
	 * @param string $rest_route A REST route, such as `/wc/store/v1/cart`.
	 *
	 * @return bool True if the route matches one of the patterns.
	 */
	public static function is_store_api_route( string $rest_route ): bool {
		foreach ( self::STORE_API_ROUTE_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $rest_route ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the list of countries in the European Economic Area (EEA).
	 *
	 * Based on the list documented at https://www.gov.uk/eu-eea.
	 *
	 * @return string[]
	 */
	public static function get_european_economic_area_countries() {
		return [
			Country_Code::AUSTRIA,
			Country_Code::BELGIUM,
			Country_Code::BULGARIA,
			Country_Code::CROATIA,
			Country_Code::CYPRUS,
			Country_Code::CZECHIA,
			Country_Code::DENMARK,
			Country_Code::ESTONIA,
			Country_Code::FINLAND,
			Country_Code::FRANCE,
			Country_Code::GERMANY,
			Country_Code::GREECE,
			Country_Code::HUNGARY,
			Country_Code::IRELAND,
			Country_Code::ICELAND,
			Country_Code::ITALY,
			Country_Code::LATVIA,
			Country_Code::LIECHTENSTEIN,
			Country_Code::LITHUANIA,
			Country_Code::LUXEMBOURG,
			Country_Code::MALTA,
			Country_Code::NORWAY,
			Country_Code::NETHERLANDS,
			Country_Code::POLAND,
			Country_Code::PORTUGAL,
			Country_Code::ROMANIA,
			Country_Code::SLOVAKIA,
			Country_Code::SLOVENIA,
			Country_Code::SPAIN,
			Country_Code::SWEDEN,
		];
	}

	/**
	 * Log directly to WC logger, bypassing WCPay's logging settings.
	 *
	 * Use for critical errors that should always be captured, or errors that can occur
	 * before WCPay settings are initialized (e.g., onboarding errors).
	 *
	 * @param string $message Log message.
	 * @param string $level   Log level: 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'.
	 */
	public static function log_to_wc( string $message, string $level = 'error' ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			$valid_levels = [ 'emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug' ];
			$level        = in_array( $level, $valid_levels, true ) ? $level : 'error';

			$logger = wc_get_logger();
			$logger->$level( $message, [ 'source' => 'woopayments' ] );
		}
	}

	/**
	 * Extract the REST route from the current request URL.
	 *
	 * @return string The REST route, or empty string if not found.
	 */
	private static function extract_rest_route_from_url(): string {
		// Extract the request path from the request URL.
		$url_parts = wp_parse_url( esc_url_raw( $_SERVER['REQUEST_URI'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( empty( $url_parts['path'] ) ) {
			return '';
		}

		$request_path = rtrim( $url_parts['path'], '/' );
		if ( empty( $request_path ) ) {
			return '';
		}

		// Remove the REST API prefix from the request path to end up with the route.
		$rest_prefix = trailingslashit( rest_get_url_prefix() );

		// For multisite subdirectory setups, we need to handle the subdirectory prefix.
		// Look for the wp-json prefix in the path and extract everything after it.
		$wp_json_pos = strpos( $request_path, '/' . rtrim( $rest_prefix, '/' ) );
		if ( false !== $wp_json_pos ) {
			return substr( $request_path, $wp_json_pos + strlen( $rest_prefix ) );
		}

		// Fallback: simple prefix replacement for non-multisite cases.
		return str_replace( $rest_prefix, '', $request_path );
	}
}
