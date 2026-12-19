<?php
/**
 * Class Buyer_Fingerprinting_Service
 *
 * @package WCPay\Fraud_Prevention
 */

namespace WCPay\Fraud_Prevention;

use WC_Geolocation;
use WC_Payments;

/**
 * Class Buyer_Fingerprinting_Service
 */
class Buyer_Fingerprinting_Service {
	/**
	 * Singleton instance.
	 *
	 * @var Buyer_Fingerprinting_Service
	 */
	private static $instance;

	/**
	 * Returns singleton instance.
	 *
	 * @return Buyer_Fingerprinting_Service
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Sets a instance to be used in request cycle.
	 * Introduced primarily for supporting unit tests.
	 *
	 * @param Buyer_Fingerprinting_Service|null $instance Instance of self.
	 */
	public static function set_instance( ?self $instance = null ) {
		self::$instance = $instance;
	}

	/**
	 * Hashes customer data for the fraud prevention.
	 *
	 * @param string $data The data you want to hash.
	 *
	 * @return string Hashed data.
	 */
	public function hash_data_for_fraud_prevention( string $data ): string {
		return hash( 'sha512', $data, false );
	}

	/**
	 * Returns fraud prevention data for the customer and optional payment order.
	 *
	 * @param string         $fingerprint User fingerprint.
	 * @param \WC_Order|null $order       Payment order, or null when adding a payment method.
	 *
	 * @return array An array of fraud prevention data for the current customer.
	 */
	public function get_hashed_data_for_customer( $fingerprint, ?\WC_Order $order = null ): array {
		$proxy_support      = $this->is_proxy_support_enabled();
		$shopper_ip_address = $this->get_shopper_ip_address( $proxy_support );

		$data = [
			'fraud_prevention_data_shopper_ip_hash' => '' !== $shopper_ip_address ? $this->hash_data_for_fraud_prevention( $shopper_ip_address ) : '',
			'fraud_prevention_data_shopper_ua_hash' => $fingerprint,
			'fraud_prevention_data_ip_country'      => $this->get_shopper_ip_country( $shopper_ip_address, $proxy_support ),
		];
		if ( $order ) {
			$data['fraud_prevention_data_cart_contents'] = $order->get_item_count();
		}

		return array_filter(
			$data,
			static function ( $value ): bool {
				return '' !== $value;
			}
		);
	}

	/**
	 * Returns the shopper's IP address for fraud-prevention purposes.
	 *
	 * Defers to WooCommerce's proxy-aware lookup by default (so sites behind a CDN read
	 * `X-Real-IP` / `X-Forwarded-For`). Reads `REMOTE_ADDR` instead when
	 * `wcpay_fraud_prevention_proxy_support` is disabled.
	 *
	 * @param bool $proxy_support Precomputed result of `is_proxy_support_enabled()`.
	 *
	 * @return string IP address, or empty string when none is available (CLI, cron).
	 */
	private function get_shopper_ip_address( bool $proxy_support ): string {
		if ( $proxy_support ) {
			return $this->normalize_ip( WC_Geolocation::get_ip_address() );
		}

		if ( empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		return $this->normalize_ip( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
	}

	/**
	 * Normalizes a raw IP value into a bare address.
	 *
	 * Accepts comma-separated lists (takes the first entry) and `address:port` forms, then
	 * validates the result. Returns an empty string when the input is not a well-formed IP.
	 *
	 * @param string $raw Raw IP value from `REMOTE_ADDR` or a proxy header.
	 *
	 * @return string
	 */
	private function normalize_ip( string $raw ): string {
		$first = trim( explode( ',', $raw )[0] );
		if ( '[' === ( $first[0] ?? '' ) ) {
			$closing = strpos( $first, ']' );
			if ( false !== $closing ) {
				$first = substr( $first, 1, $closing - 1 );
			}
		} elseif ( 1 === substr_count( $first, ':' ) ) {
			$first = strtok( $first, ':' );
		}
		return (string) rest_is_ip_address( $first );
	}

	/**
	 * Returns the shopper's country code for fraud-prevention purposes.
	 *
	 * Defers to WooCommerce's proxy-aware geolocation by default, reading `CF-IPCountry` /
	 * `X-Country-Code` first. Falls back to server-set country variables and then to
	 * geolocating the cleaned shopper address. When
	 * `wcpay_fraud_prevention_proxy_support` is disabled, skips the header-based lookup and
	 * starts from the server variables.
	 *
	 * @param string $shopper_ip_address Shopper IP address returned by `get_shopper_ip_address()`.
	 * @param bool   $proxy_support      Precomputed result of `is_proxy_support_enabled()`.
	 *
	 * @return string Two-letter country code, or empty string when it cannot be resolved.
	 */
	private function get_shopper_ip_country( string $shopper_ip_address, bool $proxy_support ): string {
		if ( $proxy_support ) {
			// Headers only first (no outbound API lookup here — the fall-through below
			// retries with the cleaned IP and does the single network lookup).
			$country = $this->geolocate_country( '', false );
			if ( '' !== $country ) {
				return $country;
			}
		}

		$server_country = $this->get_country_from_server_variables();
		if ( '' !== $server_country ) {
			return $server_country;
		}

		if ( '' === $shopper_ip_address ) {
			return '';
		}

		return $this->geolocate_country( $shopper_ip_address );
	}

	/**
	 * Geolocates the given IP without the local store-IP fallback.
	 *
	 * The store-IP fallback is kept off because it caches the store's own country against
	 * client-controlled headers. The API lookup stays on by default so stores without a local
	 * MaxMind database still get a country.
	 *
	 * @param string $ip           IP address to geolocate, or empty string to let WooCommerce
	 *                             read the request's country headers (`CF-IPCountry`,
	 *                             `X-Country-Code`, etc.).
	 * @param bool   $api_fallback Whether to allow WooCommerce's outbound API lookup. Defaults
	 *                             to true; pass false to keep the call purely header-based.
	 *
	 * @return string Two-letter country code, or empty string when geolocation returns nothing.
	 */
	private function geolocate_country( string $ip, bool $api_fallback = true ): string {
		return $this->normalize_country( (string) WC_Geolocation::geolocate_ip( $ip, false, $api_fallback )['country'] );
	}

	/**
	 * Reads the country code from server-set `$_SERVER` variables.
	 *
	 * @return string Two-letter country code, or empty string when none is set.
	 */
	private function get_country_from_server_variables(): string {
		foreach ( [ 'MM_COUNTRY_CODE', 'GEOIP_COUNTRY_CODE' ] as $header ) {
			if ( empty( $_SERVER[ $header ] ) ) {
				continue;
			}
			return $this->normalize_country( sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
		}
		return '';
	}

	/**
	 * Normalizes a country code to an uppercase two-character token, or empty string.
	 *
	 * Accepts ISO 3166-1 alpha-2 codes as well as CDN / MaxMind extensions such as `T1`
	 * (Tor), `A1` / `A2` (anonymous proxy, satellite), `EU` and `AP` so they survive
	 * the fraud fingerprint instead of becoming empty.
	 *
	 * @param string $raw Raw country value from a header, filter or geolocation lookup.
	 *
	 * @return string
	 */
	private function normalize_country( string $raw ): string {
		$code = strtoupper( trim( $raw ) );
		return 1 === preg_match( '/^[A-Z0-9]{2}$/', $code ) ? $code : '';
	}

	/**
	 * Whether the fraud-prevention lookup should defer to WooCommerce's proxy-aware behaviour.
	 *
	 * @return bool
	 */
	private function is_proxy_support_enabled(): bool {
		/**
		 * Filters the proxy-aware lookup for fraud-prevention shopper IP and country.
		 *
		 * Defaults to the "Shopper IP source" setting on the Advanced fraud protection page.
		 *
		 * @since 11.4.0
		 *
		 * @param bool $proxy_support Whether to use the proxy-aware lookup.
		 */
		return (bool) apply_filters( 'wcpay_fraud_prevention_proxy_support', $this->get_stored_proxy_support() );
	}

	/**
	 * Reads the merchant's Shopper IP source choice from the WooPayments gateway settings.
	 *
	 * @return bool
	 */
	private function get_stored_proxy_support(): bool {
		return 'yes' === WC_Payments::get_gateway()->get_option( 'fraud_prevention_proxy_support', 'yes' );
	}
}
