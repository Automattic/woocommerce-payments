<?php
/**
 * Class AdminRedirectService
 *
 * @package WooCommerce\Payments
 */

declare( strict_types=1 );

namespace WCPay\Internal\Service;

use Automattic\Jetpack\Connection\Tokens;
use WC_Payments;
use WC_Payments_Admin_Settings;
use WCPay\Internal\Proxy\HooksProxy;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Logger;
use WCPay\WC_Payments_VAT_Redirect_Service;
use WP_Error;

/**
 * Sends links from WooPayments emails to a WooPayments admin page:
 * `{home_url}/?woopayments-redirect=<type>[&<param>=<value>...]&woopayments-expires=<timestamp>&woopayments-sig=<signature>`.
 *
 * The link lives on the storefront, so it does not depend on where wp-admin is, and the target is
 * always built with `admin_url()`. Each type maps to one admin page; params are checked against a
 * strict format and anything else is dropped. The redirect itself changes nothing; the target page
 * then does what it does when opened from wp-admin (the Capital offer page, for example, asks the
 * server for a link).
 *
 * WordPress.com sets the expiry. On the same host, signed-out merchants go to the login
 * page first. Only users who can manage WooCommerce can follow a link without a valid, unexpired signature.
 */
class AdminRedirectService {
	/**
	 * Query arg holding the destination type.
	 */
	public const REDIRECT_QUERY_ARG = 'woopayments-redirect';

	/**
	 * Query arg holding the signature.
	 */
	public const SIGNATURE_QUERY_ARG = 'woopayments-sig';

	/**
	 * Query arg holding the signed expiry as a Unix timestamp.
	 */
	public const EXPIRES_QUERY_ARG = 'woopayments-expires';

	/**
	 * Version label of the signature scheme. Used as the HKDF label and the first line of the signed message.
	 * Adding tracking parameters after WordPress.com signs the query breaks the signature.
	 */
	private const SIGNATURE_PURPOSE = 'woopayments-admin-redirect-v1';

	/**
	 * Prefix added to forwarded flags on the settings URL. Mirrored by `settingsRedirectFlagPrefix` in `client/settings/settings-redirect-flags.ts`.
	 */
	private const FLAG_PREFIX = 'woopayments-flag-';

	/**
	 * Flags the settings link forwards to the settings page. Add a name here when a notice starts reading it.
	 */
	private const ALLOWED_FLAGS = [
		'rates-update',
		'campaign',
	];

	/**
	 * Settings page rows that don't use the `payment-method-{id}` element ID, by payment method ID. These
	 * are the express checkout rows in `client/settings/express-checkout/`; keep the IDs in sync with them.
	 * They are linkable without a registered gateway, as WooPay has none.
	 */
	private const ROW_IDS = [
		'woopay'     => 'express-checkouts-woopay',
		'link'       => 'express-checkouts-link',
		'apple_pay'  => 'express-checkouts-apple-google-pay',
		'google_pay' => 'express-checkouts-apple-google-pay',
		'amazon_pay' => 'express-checkouts-amazon-pay',
	];

	/**
	 * Accepted `transaction_type` values on the `transaction` type.
	 */
	private const TRANSACTION_TYPES = [ 'charge' ];

	/**
	 * Accepted `reminder` values on the `connect` type, as read by `WC_Payments_Account::maybe_redirect_by_get_param()`.
	 */
	private const CONNECT_REMINDERS = [ 'initial', 'second', '1', '2', '3', '4' ];

	/**
	 * Param formats.
	 */
	private const EXPIRES_PATTERN                = '/\A[0-9]{10}\z/';
	private const PAYOUT_ID_PATTERN              = '/\Apo_[A-Za-z0-9_]{1,250}\z/';
	private const PAYMENT_ID_PATTERN             = '/\A(?:pi|ch|py)_[A-Za-z0-9_]{1,250}\z/';
	private const BALANCE_TRANSACTION_ID_PATTERN = '/\Atxn_[A-Za-z0-9_]{1,250}\z/';
	private const DOCUMENT_ID_PATTERN            = '/\A[A-Za-z0-9_-]{1,250}\z/';
	private const DOCUMENT_TYPE_PATTERN          = '/\A[a-z0-9_]{1,64}\z/';
	private const PAYMENT_METHOD_PATTERN         = '/\A[a-z0-9_]{1,64}\z/';
	private const FLAG_VALUE_PATTERN             = '/\A[A-Za-z0-9_-]{0,64}\z/';

	/**
	 * Legacy proxy.
	 *
	 * @var LegacyProxy
	 */
	private $legacy_proxy;

	/**
	 * Hooks proxy.
	 *
	 * @var HooksProxy
	 */
	private $hooks_proxy;

	/**
	 * AdminRedirectService constructor.
	 *
	 * @param LegacyProxy $legacy_proxy Legacy proxy.
	 * @param HooksProxy  $hooks_proxy  Hooks proxy.
	 */
	public function __construct( LegacyProxy $legacy_proxy, HooksProxy $hooks_proxy ) {
		$this->legacy_proxy = $legacy_proxy;
		$this->hooks_proxy  = $hooks_proxy;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		$this->hooks_proxy->add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 1 );
	}

	/**
	 * Redirects a storefront link to its WooPayments admin page.
	 *
	 * @return void
	 */
	public function maybe_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect, authorized by signature or capability below.
		if ( ! isset( $_GET[ self::REDIRECT_QUERY_ARG ] ) && ! isset( $_GET['woopayments-settings-redirect'] ) ) {
			return;
		}

		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect, authorized below.
		$this->redirect( wp_unslash( $_GET ) );
	}

	/**
	 * Redirects an email link to a fixed admin destination.
	 *
	 * @param array $query       Unslashed query args without the VAT marker.
	 * @param bool  $vat_details Whether the VAT handler received this link.
	 * @return bool False for a rejected link. A filter may cancel an authorized redirect.
	 */
	public function redirect( array $query, bool $vat_details = false ): bool {
		// A page cache must not serve a visitor's response to a store manager.
		$this->legacy_proxy->call_function( 'nocache_headers' );

		$type = $vat_details ? WC_Payments_VAT_Redirect_Service::SIGNATURE_TYPE : ( $query[ self::REDIRECT_QUERY_ARG ] ?? 'settings' );
		$type = is_string( $type ) ? $type : '';

		$can_follow_unsigned = $this->can_follow_unsigned();
		if ( ! $can_follow_unsigned ) {
			// Legacy settings links are for store managers only, even with a signature.
			if ( ! $vat_details && ! isset( $query[ self::REDIRECT_QUERY_ARG ] ) ) {
				return false;
			}
			if ( ! $this->is_signed( $type, $query ) ) {
				return false;
			}
			if ( (int) $query[ self::EXPIRES_QUERY_ARG ] <= time() ) {
				$this->log_rejection( 'expired link' );
				wp_die(
					esc_html__( 'This link has expired. Sign in to your WordPress dashboard and open Payments.', 'woocommerce-payments' ),
					esc_html__( 'WooPayments', 'woocommerce-payments' ),
					[ 'response' => 200 ]
				);
			}
		}

		$url = $vat_details
			? $this->legacy_proxy->call_static( WC_Payments_Admin_Settings::class, 'get_settings_url', [ 'woopayments-vat-details-modal' => 'true' ] )
			: $this->get_target_url( $type, $query );
		if ( null === $url ) {
			if ( ! $can_follow_unsigned ) {
				return false;
			}
			$url = $this->get_wc_admin_url( '/payments/overview' );
		}

		if ( $this->redirect_to_admin( $url ) ) {
			// The tests intercept the redirect before WordPress sends the headers.
			exit; // @codeCoverageIgnore
		}

		return true;
	}

	/**
	 * Returns the signature of a link, or null when the site has no Jetpack connection to sign with.
	 *
	 * @param string                $type   Destination type.
	 * @param array<string, string> $params Every query arg including the Unix timestamp `woopayments-expires`, except the redirect and signature args.
	 *
	 * @return string|null Lowercase hex HMAC-SHA256.
	 */
	public function get_signature( string $type, array $params ): ?string {
		$signatures = $this->calculate_signatures( $type, $params );

		return is_wp_error( $signatures ) ? null : $signatures[0];
	}

	/**
	 * Redirects to a URL built with `admin_url()`, also when wp-admin is on another host than the storefront.
	 *
	 * Logged-out visitors go through `wp_login_url()`, which login-hiding plugins rewrite, while they block
	 * wp-admin itself. Not when wp-admin is on another host: the storefront can't see that host's login cookie,
	 * and the login page would send a merchant who is already logged in there to the dashboard.
	 *
	 * `wp_safe_redirect()` only allows the home host, so the admin host is allowed for this one redirect.
	 * Check the destination before `wp_login_url()` wraps it in `redirect_to`.
	 *
	 * @param string $url Admin URL.
	 *
	 * @return bool Whether the redirect was sent.
	 */
	private function redirect_to_admin( string $url ): bool {
		$admin_host = wp_parse_url( admin_url(), PHP_URL_HOST );
		if ( ! is_string( $admin_host ) || '' === $admin_host ) {
			return false;
		}
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== $admin_host ) {
			return false;
		}

		$allow_admin = static function ( $hosts ) use ( $admin_host ) {
			$hosts   = is_array( $hosts ) ? $hosts : [];
			$hosts[] = $admin_host;
			return $hosts;
		};

		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_user_logged_in() && is_string( $home_host ) && strtolower( $admin_host ) === strtolower( $home_host ) ) {
			$url = wp_login_url( $url );
		}

		add_filter( 'allowed_redirect_hosts', $allow_admin );
		try {
			return wp_safe_redirect( $url );
		} finally {
			remove_filter( 'allowed_redirect_hosts', $allow_admin );
		}
	}

	/**
	 * Whether the signature matches a link with a well-formed expiry, even if it has expired.
	 *
	 * @param string $type  Destination type the signature covers.
	 * @param array  $query Query args without the VAT marker.
	 *
	 * @return bool
	 */
	private function is_signed( string $type, array $query ): bool {
		$signature = $query[ self::SIGNATURE_QUERY_ARG ] ?? null;
		if ( null === $signature ) {
			return false;
		}
		if ( ! is_string( $signature ) || '' === $signature ) {
			$this->log_rejection( 'invalid signature format' );
			return false;
		}

		if ( null === $this->get_param( $query, self::EXPIRES_QUERY_ARG, self::EXPIRES_PATTERN ) ) {
			$this->log_rejection( isset( $query[ self::EXPIRES_QUERY_ARG ] ) ? 'invalid expiry' : 'missing expiry' );
			return false;
		}

		unset( $query[ self::SIGNATURE_QUERY_ARG ] );
		// The VAT handler already removed its marker, so any other argument is signed.
		if ( WC_Payments_VAT_Redirect_Service::SIGNATURE_TYPE !== $type ) {
			unset( $query[ self::REDIRECT_QUERY_ARG ] );
		}
		foreach ( $query as $value ) {
			if ( ! is_string( $value ) ) {
				$this->log_rejection( 'invalid query parameter' );
				return false;
			}
		}

		$signatures = $this->calculate_signatures( $type, $query );
		if ( is_wp_error( $signatures ) ) {
			$this->log_rejection( $signatures->get_error_message() );
			return false;
		}

		foreach ( $signatures as $expected ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		$this->log_rejection( 'signature mismatch' );
		return false;
	}

	/**
	 * Whether the current user may follow a link without a valid signature.
	 *
	 * @return bool
	 */
	private function can_follow_unsigned(): bool {
		return is_user_logged_in() && current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Returns the admin URL a link points to, or null when the type is unknown or a required param is invalid.
	 * Invalid optional params are dropped.
	 *
	 * @param string $type  Destination type.
	 * @param array  $query Query args.
	 *
	 * @return string|null
	 */
	private function get_target_url( string $type, array $query ): ?string {
		switch ( $type ) {
			case 'overview':
				return $this->get_wc_admin_url( '/payments/overview' );

			case 'payouts':
				return $this->get_wc_admin_url( '/payments/payouts' );

			case 'payout':
				$id = $this->get_param( $query, 'id', self::PAYOUT_ID_PATTERN );
				return null === $id ? null : $this->get_wc_admin_url( '/payments/payouts/details', [ 'id' => $id ] );

			case 'disputes':
				return $this->get_wc_admin_url( '/payments/disputes' );

			case 'dispute':
				$id             = $this->get_param( $query, 'id', self::PAYMENT_ID_PATTERN );
				$transaction_id = $this->get_param( $query, 'transaction_id', self::BALANCE_TRANSACTION_ID_PATTERN );
				if ( null === $id || null === $transaction_id ) {
					return null;
				}
				return $this->get_wc_admin_url(
					'/payments/transactions/details',
					[
						'id'             => $id,
						'transaction_id' => $transaction_id,
						'type'           => 'dispute',
					]
				);

			case 'transactions':
				return $this->get_wc_admin_url( '/payments/transactions' );

			case 'transaction':
				$id = $this->get_param( $query, 'id', self::PAYMENT_ID_PATTERN );
				if ( null === $id ) {
					return null;
				}
				return $this->get_wc_admin_url(
					'/payments/transactions/details',
					[
						'id'               => $id,
						'transaction_type' => $this->get_allowed_param( $query, 'transaction_type', self::TRANSACTION_TYPES ),
					]
				);

			case 'documents':
				return $this->get_wc_admin_url(
					'/payments/documents',
					[
						'document_id'   => $this->get_param( $query, 'document_id', self::DOCUMENT_ID_PATTERN ),
						'document_type' => $this->get_param( $query, 'document_type', self::DOCUMENT_TYPE_PATTERN ),
					]
				);

			case 'settings':
				return $this->get_settings_url( $query );

			case 'stripe-dashboard':
				return admin_url( 'admin.php?wcpay-link-handler&type=login_link' );

			case 'capital-offer':
				return admin_url( 'admin.php?wcpay-loan-offer' );

			case 'connect':
				return $this->get_wc_admin_url(
					'/payments/connect',
					[ 'wcpay-connect-redirect' => $this->get_allowed_param( $query, 'reminder', self::CONNECT_REMINDERS ) ]
				);

			default:
				return null;
		}
	}

	/**
	 * Signs a link or explains why the connection cannot sign it.
	 *
	 * @param string                $type   Destination type.
	 * @param array<string, string> $params Signed query parameters.
	 * @return string[]|WP_Error Signatures in Jetpack's token order, or the reason signing failed.
	 */
	private function calculate_signatures( string $type, array $params ) {
		$blog_id = $this->legacy_proxy->call_static( 'Jetpack_Options', 'get_option', 'id' );
		if ( ! ( is_int( $blog_id ) || is_string( $blog_id ) ) || '' === (string) $blog_id ) {
			return new WP_Error( 'missing_blog_id', 'missing blog ID' );
		}

		$tokens = new Tokens();
		// Looking up a locked token would disconnect the site.
		if ( $tokens->is_locked() ) {
			return new WP_Error( 'locked_blog_token', 'locked blog token' );
		}

		$blog_token = $tokens->get_access_token()->secret ?? null;
		if ( ! is_string( $blog_token ) || '' === $blog_token ) {
			return new WP_Error( 'missing_blog_token', 'missing blog token' );
		}

		// Jetpack prefers a special token (prefixed with ";") on Atomic.
		// Existing links can still use the normal blog token.
		$blog_tokens = [ $blog_token ];
		if ( ';' === $blog_token[0] ) {
			$normal_token = $tokens->get_access_token( false, Tokens::MAGIC_NORMAL_TOKEN_KEY )->secret ?? null;
			if ( is_string( $normal_token ) && '' !== $normal_token ) {
				$blog_tokens[] = $normal_token;
			}
		}

		ksort( $params );
		$message = implode(
			"\n",
			[
				self::SIGNATURE_PURPOSE,
				(string) $blog_id,
				$type,
				http_build_query( $params, '', '&', PHP_QUERY_RFC3986 ),
			]
		);

		$signatures = [];
		foreach ( $blog_tokens as $secret ) {
			$signatures[] = hash_hmac( 'sha256', $message, hash_hkdf( 'sha256', $secret, 32, self::SIGNATURE_PURPOSE ) );
		}

		return $signatures;
	}

	/**
	 * Suppresses repeated warnings for five minutes, though simultaneous requests can both log.
	 *
	 * @param string $reason Fixed reason without any link or token data.
	 */
	private function log_rejection( string $reason ): void {
		if ( ! $this->legacy_proxy->call_static( Logger::class, 'can_log' ) ) {
			return;
		}

		$key = 'wcpay_redirect_' . sanitize_key( str_replace( ' ', '_', $reason ) );
		if ( false !== get_transient( $key ) ) {
			return;
		}

		set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );
		$this->legacy_proxy->call_static( Logger::class, 'warning', 'Rejected WooPayments email link: ' . $reason . '.' );
	}

	/**
	 * Returns the WooPayments settings URL, scrolled to `method` and with the allowed flags forwarded.
	 *
	 * @param array $query Query args.
	 *
	 * @return string
	 */
	private function get_settings_url( array $query ): string {
		$args = [];

		$method = $this->get_param( $query, 'method', self::PAYMENT_METHOD_PATTERN );
		if ( null !== $method && ( isset( self::ROW_IDS[ $method ] ) || $this->is_known_payment_method( $method ) ) ) {
			$args['anchor'] = rawurlencode( '#' . ( self::ROW_IDS[ $method ] ?? 'payment-method-' . $method ) );
		}

		foreach ( self::ALLOWED_FLAGS as $flag ) {
			$value = $this->get_param( $query, $flag, self::FLAG_VALUE_PATTERN );
			if ( null !== $value ) {
				$args[ self::FLAG_PREFIX . $flag ] = '' === $value ? '1' : $value;
			}
		}

		return $this->legacy_proxy->call_static( WC_Payments_Admin_Settings::class, 'get_settings_url', $args );
	}

	/**
	 * Whether the ID belongs to a payment method WooPayments registers a gateway for.
	 *
	 * @param string $payment_method Payment method ID.
	 *
	 * @return bool
	 */
	private function is_known_payment_method( string $payment_method ): bool {
		$gateway_map = $this->legacy_proxy->call_static( WC_Payments::class, 'get_payment_gateway_map' );

		return is_array( $gateway_map ) && array_key_exists( $payment_method, $gateway_map );
	}

	/**
	 * Returns a WooCommerce admin URL for a WooPayments page.
	 *
	 * @param string                     $path Page path.
	 * @param array<string, string|null> $args Validated query args. Null omits an optional parameter.
	 *
	 * @return string
	 */
	private function get_wc_admin_url( string $path, array $args = [] ): string {
		$args = array_merge(
			[
				'page' => 'wc-admin',
				'path' => $path,
			],
			array_filter( $args, 'is_string' )
		);

		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Returns a param when it is a string matching the pattern.
	 *
	 * @param array  $query   Query args.
	 * @param string $name    Param name.
	 * @param string $pattern Regular expression the value must match.
	 *
	 * @return string|null
	 */
	private function get_param( array $query, string $name, string $pattern ): ?string {
		$value = $query[ $name ] ?? null;

		return is_string( $value ) && 1 === preg_match( $pattern, $value ) ? $value : null;
	}

	/**
	 * Returns a param when it is one of the allowed values.
	 *
	 * @param array    $query   Query args.
	 * @param string   $name    Param name.
	 * @param string[] $allowed Allowed values.
	 *
	 * @return string|null
	 */
	private function get_allowed_param( array $query, string $name, array $allowed ): ?string {
		$value = $query[ $name ] ?? null;

		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : null;
	}
}
