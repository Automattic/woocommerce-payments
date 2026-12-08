<?php
/**
 * Class WC_Payments_Express_Checkout_Currency_Guard_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use WCPay\Constants\Currency_Code;

/**
 * Unit tests for the ECE currency guard that rejects order placement when
 * the cart currency has drifted away from the one the Stripe Element booted
 * with.
 */
class WC_Payments_Express_Checkout_Currency_Guard_Test extends WCPAY_UnitTestCase {

	/**
	 * @var WC_Payments_Express_Checkout_Currency_Guard
	 */
	private $guard;

	public function set_up() {
		parent::set_up();
		$this->guard = new WC_Payments_Express_Checkout_Currency_Guard();
	}

	private function build_order( string $currency ): WC_Order {
		$order = new WC_Order();
		$order->set_currency( $currency );

		return $order;
	}

	/**
	 * @param array<string, string|null> $headers Header overrides. Null omits the header.
	 */
	private function build_request( array $headers = [] ): WP_REST_Request {
		$ece_headers = array_merge(
			[
				'X-WooPayments-Tokenized-Cart'       => 'true',
				'X-WooPayments-Tokenized-Cart-Nonce' => wp_create_nonce( 'woopayments_tokenized_cart_nonce' ),
			],
			$headers
		);

		$request = new WP_REST_Request( 'POST' );
		foreach ( $ece_headers as $header => $value ) {
			if ( null !== $value ) {
				$request->set_header( $header, $value );
			}
		}

		return $request;
	}

	public function test_does_not_throw_when_request_is_not_an_ece_request() {
		// No tokenized-cart header — fail-open.
		$req = $this->build_request(
			[
				'X-WooPayments-Tokenized-Cart'   => null,
				'X-WooPayments-Payment-Currency' => 'usd',
			]
		);

		$this->guard->assert_currency_matches_element( $this->build_order( Currency_Code::EURO ), $req );

		$this->assertTrue( true );
	}

	public function test_does_not_throw_when_tokenized_cart_nonce_is_invalid() {
		$req = $this->build_request(
			[
				'X-WooPayments-Tokenized-Cart-Nonce' => 'not-a-valid-nonce',
				'X-WooPayments-Payment-Currency'     => 'usd',
			]
		);

		$this->guard->assert_currency_matches_element( $this->build_order( Currency_Code::EURO ), $req );

		$this->assertTrue( true );
	}

	public function test_does_not_throw_when_currency_header_is_missing() {
		$req = $this->build_request();

		$this->guard->assert_currency_matches_element( $this->build_order( Currency_Code::EURO ), $req );

		$this->assertTrue( true );
	}

	public function test_does_not_throw_when_currency_header_is_empty() {
		$req = $this->build_request( [ 'X-WooPayments-Payment-Currency' => '' ] );

		$this->guard->assert_currency_matches_element( $this->build_order( Currency_Code::EURO ), $req );

		$this->assertTrue( true );
	}

	public function test_does_not_throw_when_currencies_match_case_insensitively() {
		$req   = $this->build_request( [ 'X-WooPayments-Payment-Currency' => 'uSd' ] );
		$order = $this->build_order( Currency_Code::UNITED_STATES_DOLLAR );

		$this->guard->assert_currency_matches_element( $order, $req );

		$this->assertSame( 'USD', $order->get_currency() );
		$this->assertSame( 'uSd', $req->get_header( 'X-WooPayments-Payment-Currency' ) );
	}

	public function test_register_hooks_the_assertion_on_store_api_order_build() {
		global $wp_filter, $wp_actions, $wp_current_filter;

		$hook        = 'woocommerce_store_api_checkout_update_order_from_request';
		$callbacks   = $wp_filter[ $hook ] ?? null;
		$action_runs = $wp_actions[ $hook ] ?? null;
		$hook_stack  = $wp_current_filter;
		unset( $wp_filter[ $hook ] );

		$order = $this->build_order( Currency_Code::EURO );
		$req   = $this->build_request( [ 'X-WooPayments-Payment-Currency' => Currency_Code::UNITED_STATES_DOLLAR ] );

		try {
			WC_Payments_Express_Checkout_Currency_Guard::register();
			do_action( $hook, $order, $req ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Exercise the checkout action registered above.
			$this->fail( 'Expected the registered checkout guard to reject a currency mismatch.' );
		} catch ( RouteException $e ) {
			$this->assertSame( 'wcpay_express_checkout_currency_mismatch', $e->getErrorCode() );
		} finally {
			// WordPress leaves the action on its stack when a callback throws.
			$wp_current_filter = $hook_stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			unset( $wp_filter[ $hook ], $wp_actions[ $hook ] );
			if ( null !== $callbacks ) {
				$wp_filter[ $hook ] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			if ( null !== $action_runs ) {
				$wp_actions[ $hook ] = $action_runs; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	public function test_throws_route_exception_on_currency_mismatch() {
		$req = $this->build_request( [ 'X-WooPayments-Payment-Currency' => Currency_Code::UNITED_STATES_DOLLAR ] );

		$order = $this->build_order( Currency_Code::EURO );

		try {
			$this->guard->assert_currency_matches_element( $order, $req );
			$this->fail( 'Expected RouteException, none thrown.' );
		} catch ( RouteException $e ) {
			$this->assertSame(
				'wcpay_express_checkout_currency_mismatch',
				$e->getErrorCode()
			);
			$this->assertSame( 400, $e->getCode() );
			$this->assertStringContainsString( 'USD', $e->getMessage() );
			$this->assertStringContainsString( 'EUR', $e->getMessage() );
		}
	}
}
