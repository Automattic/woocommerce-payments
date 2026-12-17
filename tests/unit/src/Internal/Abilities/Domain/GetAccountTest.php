<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetAccount.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetAccount;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetAccount
 */
class GetAccountTest extends WCPAY_UnitTestCase {

	public function test_execute_returns_wp_error_when_account_data_is_empty_array(): void {
		// Simulate the init-failure path: WC_Payments_Account::get_cached_account_data()
		// returns false on an API error, the controller wraps it via
		// rest_ensure_response(false), and delegate_to_rest_controller() unwraps
		// the boolean false to []. The execute guard must convert that []
		// sentinel back into the documented WP_Error contract.
		$filter = function ( $result, $server, $request ) {
			if ( $request->get_route() === '/wc/v3/payments/accounts' ) {
				return new \WP_REST_Response( false, 200 );
			}
			return $result;
		};
		// This fixture owns the diagnostic from the synthetic abilities error.
		$discard_ability_log = static function ( $message, $level, $context ) {
			$fixture_message = 'execute_get_account: WooPayments account not initialized — delegate returned an empty array.';
			return 'woopayments-abilities' === ( $context['source'] ?? null ) && $fixture_message === $message ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_ability_log, 10, 3 );
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetAccount::execute( null );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
			remove_filter( 'woocommerce_logger_log_message', $discard_ability_log );
		}

		$this->assertInstanceOf(
			\WP_Error::class,
			$result,
			'execute must convert the [] init-failure sentinel back into a WP_Error.'
		);
		$this->assertSame(
			'wcpay_not_initialized',
			$result->get_error_code(),
			'execute must surface the wcpay_not_initialized error code so callers using is_wp_error() can detect init failure.'
		);
	}

	public function test_execute_returns_account_data_on_success(): void {
		$account = [
			'status'  => 'complete',
			'country' => 'US',
		];
		$filter  = function ( $result, $server, $request ) use ( $account ) {
			if ( $request->get_route() === '/wc/v3/payments/accounts' ) {
				return new \WP_REST_Response( $account, 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetAccount::execute( null );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertSame( $account, $result );
	}
}
