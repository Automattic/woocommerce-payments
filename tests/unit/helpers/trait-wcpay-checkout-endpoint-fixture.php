<?php
/**
 * Checkout endpoint fixture for PHPUnit tests.
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Database_Cache;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;

/**
 * Views WooCommerce's checkout endpoints (the order receipt, the order-pay page) the way WordPress resolves them, on a
 * store connected to a WooPayments account in test mode.
 *
 * Only the HTTP transport to the WooPayments server is a double: the account service, its cache, WooPay's checks and
 * the express checkout helper are the real ones. Call tear_down_checkout_endpoint_fixture() from tear_down().
 */
trait WCPay_Checkout_Endpoint_Fixture {
	/**
	 * Filter that makes the viewed page the checkout page.
	 *
	 * @var callable|null
	 */
	private $checkout_endpoint_page_filter;

	/**
	 * The WooPayments database cache and account service before the fixture replaced them.
	 *
	 * @var array|null
	 */
	private $checkout_endpoint_original_cache_and_account;

	/**
	 * WooCommerce's cached cart and checkout page types before the fixture first cleared them.
	 *
	 * @var array|null
	 */
	private $checkout_endpoint_original_page_types;

	/**
	 * Cart, session and fraud prevention service before the fixture gave the shopper an empty cart. The service is
	 * built on first use from the session of that moment, so one built during a test would keep the test's session.
	 *
	 * @var array|null
	 */
	private $checkout_endpoint_original_cart_and_session;

	/**
	 * Checkout page content with the checkout block, as a new store has it.
	 *
	 * @return string
	 */
	private static function checkout_block_content(): string {
		return '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->';
	}

	/**
	 * Requests the checkout page with WooCommerce endpoint query arguments, for example `order-received`, and lets
	 * WordPress and WooCommerce parse the request.
	 *
	 * @param array  $endpoint_args Endpoint query arguments, such as `[ 'order-pay' => '7727', 'order-received' => '' ]`.
	 * @param string $content       Checkout page content. The checkout block when empty.
	 * @return int The checkout page ID.
	 */
	private function view_checkout_endpoint( array $endpoint_args, string $content = '' ): int {
		$page_id                             = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '' !== $content ? $content : self::checkout_block_content(),
			]
		);
		$this->checkout_endpoint_page_filter = static function () use ( $page_id ) {
			return $page_id;
		};
		add_filter( 'woocommerce_get_checkout_page_id', $this->checkout_endpoint_page_filter );
		// A test request has already sent its output, so the session cookie WooCommerce sets on checkout endpoints can't go.
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		// On an order-pay request WooCommerce's session marks itself as having a cookie. The session the tests share
		// would keep that mark, so every later test would see a shopper with an active session.
		$shared_session = $this->checkout_endpoint_original_cart_and_session[1] ?? WC()->session;
		if ( is_object( $shared_session ) ) {
			remove_action( 'wp', [ $shared_session, 'maybe_set_customer_session_cookie' ], 99 );
		}
		$this->go_to( add_query_arg( $endpoint_args, get_permalink( $page_id ) ) );
		// WooCommerce works out once per request whether the page is the cart or checkout; this is a new request.
		$this->set_cached_page_types( [] );

		return $page_id;
	}

	/**
	 * Sets WooCommerce's per-request cache of the cart and checkout page types, remembering the first values it replaces.
	 *
	 * @param array $values Property name => value; missing properties are cleared.
	 */
	private function set_cached_page_types( array $values ) {
		$class = \Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::class;
		foreach ( [ 'is_cart_page', 'is_checkout_page' ] as $name ) {
			if ( ! property_exists( $class, $name ) ) {
				continue;
			}
			$property = new ReflectionProperty( $class, $name );
			$property->setAccessible( true );
			if ( null === $this->checkout_endpoint_original_page_types || ! array_key_exists( $name, $this->checkout_endpoint_original_page_types ) ) {
				$this->checkout_endpoint_original_page_types          = $this->checkout_endpoint_original_page_types ?? [];
				$this->checkout_endpoint_original_page_types[ $name ] = $property->getValue();
			}
			$property->setValue( null, $values[ $name ] ?? null );
		}
	}

	/**
	 * Connects the store to a synthetic WooPayments account, with WooPayments in test mode.
	 *
	 * The real account service reads the account from a real cache seeded with it, as a store has it between
	 * refreshes; the HTTP transport double only reports the server connection.
	 *
	 * @return WC_Payments_Account The account service, also set as WooPayments' own.
	 */
	private function connect_test_mode_account(): WC_Payments_Account {
		$this->capture_option_cache( Database_Cache::ACCOUNT_KEY );
		$this->restore_captured_option_cache_on_tear_down();
		WC_Payments::mode()->test();

		$cache = new Database_Cache();
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id'                 => 'acct_checkout_endpoint',
				'country'                    => 'US',
				'status'                     => 'complete',
				'is_live'                    => true,
				'payments_enabled'           => true,
				'test_publishable_key'       => 'pk_test_checkout_endpoint',
				'live_publishable_key'       => 'pk_live_checkout_endpoint',
				'capabilities'               => [ 'card_payments' => 'active' ],
				'platform_checkout_eligible' => true,
			]
		);

		/** @var WC_Payments_Http&\PHPUnit\Framework\MockObject\MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'is_connected' )->willReturn( true );
		$api_client = new WC_Payments_API_Client( 'checkout-endpoint-test', $http, new WC_Payments_DB() );
		$account    = new WC_Payments_Account(
			$api_client,
			$cache,
			WC_Payments::get_action_scheduler_service(),
			new WC_Payments_Onboarding_Service( $api_client, $cache, WC_Payments::get_session_service() ),
			new WC_Payments_Redirect_Service( $api_client )
		);

		$this->checkout_endpoint_original_cache_and_account = $this->checkout_endpoint_original_cache_and_account ?? [ WC_Payments::get_database_cache(), WC_Payments::get_account_service() ];
		WC_Payments::set_database_cache( $cache );
		WC_Payments::set_account_service( $account );

		return $account;
	}

	/**
	 * Turns WooPay on the way the merchant does, offered at checkout and on product pages to guests, with WooPayments
	 * available at checkout.
	 *
	 * @param WC_Payment_Gateway_WCPay $gateway The gateway.
	 */
	private function turn_on_woopay( WC_Payment_Gateway_WCPay $gateway ) {
		$this->capture_option_cache( $gateway->get_option_key(), 'woocommerce_enable_guest_checkout' );
		$this->restore_captured_option_cache_on_tear_down();
		$this->preserve_gateway_settings( $gateway );
		$gateway->update_option( 'enabled', 'yes' );
		$gateway->update_option( 'platform_checkout', 'yes' );
		$gateway->update_option( 'express_checkout_checkout_methods', [ 'woopay' ] );
		$gateway->update_option( 'express_checkout_product_methods', [ 'woopay' ] );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );

		// The gateway's own availability reads the account's payment method capabilities, which this fixture's
		// account doesn't model; WooCommerce's filter makes it available, as on a store that accepts cards.
		add_filter(
			'woocommerce_available_payment_gateways',
			static function ( $gateways ) use ( $gateway ) {
				$gateways[ WC_Payment_Gateway_WCPay::GATEWAY_ID ] = $gateway;
				return $gateways;
			}
		);
	}

	/**
	 * Gives the shopper what they have right after paying: a session with an empty cart.
	 */
	private function use_empty_cart() {
		$this->checkout_endpoint_original_cart_and_session = $this->checkout_endpoint_original_cart_and_session ?? [ WC()->cart, WC()->session, self::fraud_prevention_service_instance()->getValue() ];
		WC()->session                                      = new WC_Session_Handler();
		WC()->session->set( 'cart', [] );
		WC()->cart = new WC_Cart();
	}

	/**
	 * Creates a published, purchasable simple product.
	 *
	 * @return int The product ID.
	 */
	private function create_offer_product(): int {
		$product = WC_Helper_Product::create_simple_product( false );
		// SKUs are unique in the store; the helper's fixed one would clash with products other tests left.
		$product->set_sku( '' );
		// Without a reviews tab: rendering one loads a comments template the test theme lacks.
		$product->set_reviews_allowed( false );

		return $product->save();
	}

	/**
	 * Runs an enqueue callback against fresh script and style registries, so assets other tests enqueued don't count,
	 * and restores the originals afterwards.
	 *
	 * @param callable(): void $enqueue The enqueue action to run.
	 * @return array{0: WP_Scripts, 1: WP_Styles} The registries the callback used.
	 */
	private function run_in_fresh_registries( callable $enqueue ): array {
		$registry_names      = [
			'wp_scripts',
			'wp_styles',
			'wp_script_modules',
			'wp_interactivity',
		];
		$previous_registries = array_intersect_key( $GLOBALS, array_flip( $registry_names ) );

		try {
			foreach ( $registry_names as $name ) {
				unset( $GLOBALS[ $name ] );
			}

			// WordPress can register default modules and their navigation support while initializing scripts.
			wp_scripts();
			wp_styles();

			$enqueue();

			return [ wp_scripts(), wp_styles() ];
		} finally {
			foreach ( $registry_names as $name ) {
				if ( array_key_exists( $name, $previous_registries ) ) {
					$GLOBALS[ $name ] = $previous_registries[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	/**
	 * Undoes what the fixture changed outside the database and the hooks, which WordPress restores itself.
	 */
	private function tear_down_checkout_endpoint_fixture() {
		if ( null !== $this->checkout_endpoint_page_filter ) {
			remove_filter( 'woocommerce_get_checkout_page_id', $this->checkout_endpoint_page_filter );
			$this->checkout_endpoint_page_filter = null;
			// WordPress 6.0's test case resets $wp_query but leaves the main query of the viewed page in place, and
			// code that reads the main query (the express checkout helper, for a product shortcode) would still see it.
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- ends the test request, as later WordPress test cases do.
			$GLOBALS['wp_the_query'] = new WP_Query();
			$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
		if ( null !== $this->checkout_endpoint_original_page_types ) {
			$this->set_cached_page_types( $this->checkout_endpoint_original_page_types );
			$this->checkout_endpoint_original_page_types = null;
		}
		if ( isset( $GLOBALS['wp'] ) ) {
			unset( $GLOBALS['wp']->query_vars['order-received'], $GLOBALS['wp']->query_vars['order-pay'] );
		}
		if ( null !== $this->checkout_endpoint_original_cache_and_account ) {
			[ $cache, $account ] = $this->checkout_endpoint_original_cache_and_account;
			WC_Payments::set_database_cache( $cache );
			WC_Payments::set_account_service( $account );
			$this->checkout_endpoint_original_cache_and_account = null;
		}
		if ( null !== $this->checkout_endpoint_original_cart_and_session ) {
			[ WC()->cart, WC()->session, $fraud_prevention_service ] = $this->checkout_endpoint_original_cart_and_session;
			Fraud_Prevention_Service::set_instance( $fraud_prevention_service );
			$this->checkout_endpoint_original_cart_and_session = null;
		}
	}

	/**
	 * The fraud prevention service's instance, readable without building one.
	 *
	 * @return ReflectionProperty
	 */
	private static function fraud_prevention_service_instance(): ReflectionProperty {
		$instance = new ReflectionProperty( Fraud_Prevention_Service::class, 'instance' );
		$instance->setAccessible( true );

		return $instance;
	}
}
