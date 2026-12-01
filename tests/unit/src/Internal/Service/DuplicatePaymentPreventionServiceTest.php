<?php
/**
 * Class DuplicatePaymentPreventionServiceTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\Service;

use WCPay\Internal\Proxy\HooksProxy;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\DuplicatePaymentPreventionService;
use WCPay\Internal\Service\SessionService;
use WCPAY_UnitTestCase;
use WC_Session_Handler;
use WP_Hook;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Duplicate payment prevention service tests.
 */
class DuplicatePaymentPreventionServiceTest extends WCPAY_UnitTestCase {
	/**
	 * Service under test.
	 *
	 * @var DuplicatePaymentPreventionService
	 */
	private $sut;

	/**
	 * @var SessionService|MockObject
	 */
	private $mock_session_service;


	/**
	 * Set up the test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->mock_session_service = $this->createMock( SessionService::class );
		$this->sut                  = new DuplicatePaymentPreventionService(
			$this->mock_session_service,
			new HooksProxy(),
			new LegacyProxy()
		);
	}

	public function test_init_hooks() {
		$callback = [ $this->sut, 'clear_session_processing_order_after_landing_order_received_page' ];
		$this->sut->init_hooks();

		try {
			// WooCommerce clears the cart at priority 20.
			$this->assertSame( 21, has_action( 'template_redirect', $callback ) );
		} finally {
			remove_action( 'template_redirect', $callback, 21 );
		}
	}

	public function provider_get_session_processing_order() {
		return [
			'no session order ID'                  => [ null, 't_current', null ],
			'has session order ID but not integer' => [ '111', 't_current', 111 ],
			'has session order ID'                 => [ 555, 't_current', 555 ],
			'stored without a session ID'          => [ 555, null, null ],
		];
	}

	/**
	 * @dataProvider provider_get_session_processing_order
	 */
	public function test_get_session_processing_order( $session_order_id, $session_order_owner, $expected ) {
		$this->mock_session_service
			->method( 'get' )
			->willReturnMap(
				[
					[ $this->sut::SESSION_KEY_PROCESSING_ORDER, null, $session_order_id ],
					[ $this->sut::SESSION_KEY_PROCESSING_ORDER_OWNER, null, $session_order_owner ],
				]
			);
		$this->mock_session_service
			->method( 'get_session_id' )
			->willReturn( 't_current' );

		// Act.
		$result = $this->sut->get_session_processing_order();

		$this->assertSame( $expected, $result );
	}

	public function provider_receipt_cleanup() {
		return [
			'off receipt with matching ID' => [ false, 999, 999, true, 999 ],
			'receipt without order ID'     => [ true, null, 999, true, 999 ],
			'receipt for another order'    => [ true, 456, 999, true, 999 ],
			'marker from another session'  => [ true, 999, 999, false, 999 ],
			'no processing marker'         => [ true, 999, null, true, null ],
			'matching receipt and owner'   => [ true, 999, 999, true, null ],
		];
	}

	/**
	 * @dataProvider provider_receipt_cleanup
	 */
	public function test_receipt_redirect_preserves_or_clears_the_processing_marker(
		bool $is_receipt,
		?int $receipt_order_id,
		?int $processing_order_id,
		bool $owns_marker,
		?int $expected_order_id
	) {
		global $wp, $wp_filter;

		$previous_session = WC()->session;
		$previous_query   = $wp->query_vars;
		$previous_hook    = $wp_filter['template_redirect'] ?? null;
		$previous_cookies = $_COOKIE;
		$previous_user_id = get_current_user_id();
		$is_receipt_page  = static function () use ( $is_receipt ): bool {
			return $is_receipt;
		};

		$legacy_proxy    = new LegacyProxy();
		$session_service = new SessionService( $legacy_proxy );
		$service         = new DuplicatePaymentPreventionService( $session_service, new HooksProxy(), $legacy_proxy );

		// Isolate the receipt handler from other callbacks that can redirect or exit.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		$wp_filter['template_redirect'] = new WP_Hook();
		add_filter( 'woocommerce_is_order_received_page', $is_receipt_page );

		try {
			// Start a guest session without reading or changing the incoming shopper's cookie.
			$_COOKIE = [];
			wp_set_current_user( 0 );
			WC()->session = new WC_Session_Handler();
			WC()->session->init_session_cookie();
			if ( null === $receipt_order_id ) {
				unset( $wp->query_vars['order-received'] );
			} else {
				$wp->query_vars['order-received'] = $receipt_order_id;
			}

			WC()->session->set( 'wcpay_processing_order', $processing_order_id );
			WC()->session->set( 'wcpay_processing_order_session', $owns_marker ? $session_service->get_session_id() : 'another-shopper' );

			if ( ! $owns_marker ) {
				$this->assertNull( $service->get_session_processing_order() );
			}

			$service->init_hooks();
			$wp_filter['template_redirect']->do_action( [] ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Dispatch the isolated WordPress hook.

			$this->assertSame( $expected_order_id, WC()->session->get( 'wcpay_processing_order' ) );
		} finally {
			WC()->session   = $previous_session;
			$wp->query_vars = $previous_query;
			$_COOKIE        = $previous_cookies;
			wp_set_current_user( $previous_user_id );
			remove_filter( 'woocommerce_is_order_received_page', $is_receipt_page );
			if ( null === $previous_hook ) {
				unset( $wp_filter['template_redirect'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original hook.
				$wp_filter['template_redirect'] = $previous_hook;
			}
		}
	}
}
