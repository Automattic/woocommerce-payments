<?php
/**
 * Class Experimental_Abtest_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Experimental ABTest Test class
 */
class Experimental_Abtest_Test extends WCPAY_UnitTestCase {
	public function test_get_variation_returns_control_if_consent_is_false() {
		$abtest = new \WCPay\Experimental_Abtest( '', 'woocommerce', false );

		$result = $abtest->get_variation( 'test_name' );

		$this->assertSame( $result, 'control' );
	}

	public function test_get_variation_returns_control_if_test_name_is_empty() {
		$requests = $this->stub_explat_response( '{"variations":{"":"treatment"},"ttl":7200}' );
		$abtest   = new \WCPay\Experimental_Abtest( 'jetpack:anonJ', 'woocommerce', true );

		$result = $abtest->get_variation( '' );

		$this->assertSame( 'control', $result );
		$this->assertSame( 0, $requests->count );
	}

	public function test_get_variation_returns_control_if_test_name_is_invalid() {
		$requests = $this->stub_explat_response( '{"variations":{"invalid-test-name":"treatment"},"ttl":7200}' );
		$abtest   = new \WCPay\Experimental_Abtest( 'jetpack:anonK', 'woocommerce', true );

		$result = $abtest->get_variation( 'invalid-test-name' );

		$this->assertSame( 'control', $result );
		$this->assertSame( 0, $requests->count );
	}

	public function test_cached_assignments_are_scoped_to_the_participant() {
		$first_participant  = 'woo:cJ8kL2mN';
		$second_participant = 'woo:pQ4rS6tU';
		$assignments        = [
			$first_participant  => 'treatment_a',
			$second_participant => 'treatment_b',
		];
		$requested          = [];

		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( $assignments, &$requested ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				$query = [];
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$participant = $query['anon_id'] ?? '';
				$requested[] = $participant;

				return [
					'body' => wp_json_encode(
						[
							'variations' => [ 'some_test' => $assignments[ $participant ] ?? null ],
							'ttl'        => 7200,
						]
					),
				];
			},
			10,
			3
		);

		$first         = ( new \WCPay\Experimental_Abtest( $first_participant, 'woocommerce', true ) )->get_variation( 'some_test' );
		$second        = ( new \WCPay\Experimental_Abtest( $second_participant, 'woocommerce', true ) )->get_variation( 'some_test' );
		$cached_first  = ( new \WCPay\Experimental_Abtest( $first_participant, 'woocommerce', true ) )->get_variation( 'some_test' );
		$cached_second = ( new \WCPay\Experimental_Abtest( $second_participant, 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame( 'treatment_a', $first );
		$this->assertSame( 'treatment_b', $second );
		$this->assertSame( 'treatment_a', $cached_first );
		$this->assertSame( 'treatment_b', $cached_second );
		$this->assertSame( [ 'woo:cJ8kL2mN', 'woo:pQ4rS6tU' ], $requested );
	}

	public function test_empty_variations_response_is_cached_so_it_is_not_re_requested() {
		$requests = $this->stub_explat_response( '{"variations":{},"assignments":{},"ttl":7200}' );
		$abtest   = new \WCPay\Experimental_Abtest( 'jetpack:anonA', 'woocommerce', true );

		$first  = $abtest->get_variation( 'some_test' );
		$second = ( new \WCPay\Experimental_Abtest( 'jetpack:anonA', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame( 'control', $first );
		$this->assertSame( 'control', $second, 'A cached no-assignment must still resolve to control.' );
		$this->assertSame( 1, $requests->count, 'ExPlat must be called once, not on every page load.' );
	}

	public function test_cached_no_assignment_is_not_mistaken_for_a_real_assignment() {
		$this->stub_explat_response( '{"variations":{},"assignments":{},"ttl":7200}' );

		// Onboarding_Experiment_Abtest returns null on WP_Error so a missing assignment
		// is never persisted. That must hold for the cached path too.
		$first  = new \WCPay\Onboarding_Experiment_Abtest( 'jetpack:anonB', 'woocommerce', true );
		$second = new \WCPay\Onboarding_Experiment_Abtest( 'jetpack:anonB', 'woocommerce', true );

		$this->assertNull( $first->get_variation( 'some_test' ) );
		$this->assertNull( $second->get_variation( 'some_test' ), 'A cached no-assignment must stay indistinguishable from a fresh one.' );
	}

	public function test_the_anon_id_reaches_explat_unmangled() {
		$captured = null;

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				$captured = $url;

				return [ 'body' => '{"variations":{},"assignments":{},"ttl":7200}' ];
			},
			10,
			3
		);

		( new \WCPay\Experimental_Abtest( 'woo:aB+c/dEfGhIjKlMnOpQr', 'woocommerce', true ) )->get_variation( 'some_test' );

		$query = [];
		parse_str( (string) wp_parse_url( (string) $captured, PHP_URL_QUERY ), $query );

		$this->assertSame(
			'woo:aB+c/dEfGhIjKlMnOpQr',
			$query['anon_id'] ?? null,
			'A + must not arrive as a space, or the assignment is keyed on a different identity.'
		);
	}

	public function test_a_non_numeric_ttl_is_not_cached() {
		$requests = $this->stub_explat_response( '{"variations":{"some_test":"treatment"},"ttl":"soon"}' );

		( new \WCPay\Experimental_Abtest( 'jetpack:anonD', 'woocommerce', true ) )->get_variation( 'some_test' );
		( new \WCPay\Experimental_Abtest( 'jetpack:anonD', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame(
			2,
			$requests->count,
			'A non-numeric ttl casts to 0, which set_transient() reads as no expiry.'
		);
	}

	public function test_a_fractional_ttl_is_not_cached() {
		$requests = $this->stub_explat_response( '{"variations":{"some_test":"treatment"},"ttl":0.5}' );

		( new \WCPay\Experimental_Abtest( 'jetpack:anonE', 'woocommerce', true ) )->get_variation( 'some_test' );
		( new \WCPay\Experimental_Abtest( 'jetpack:anonE', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame(
			2,
			$requests->count,
			'A sub-second ttl casts to 0, which set_transient() reads as no expiry.'
		);
	}

	public function test_a_transport_failure_is_not_re_requested_within_the_backoff_window() {
		$requests = $this->stub_explat_response( new WP_Error( 'http_request_failed', 'Timed out.' ) );

		$first  = ( new \WCPay\Experimental_Abtest( 'jetpack:anonC', 'woocommerce', true ) )->get_variation( 'some_test' );
		$second = ( new \WCPay\Experimental_Abtest( 'jetpack:anonC', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame( 'control', $first );
		$this->assertSame( 'control', $second );
		$this->assertSame( 1, $requests->count, 'An outage must not add a blocking request to every page load.' );
	}

	public function test_a_transport_failure_backs_off_briefly_not_for_the_assignment_ttl() {
		$participant = 'jetpack:anonF';
		$requests    = 0;

		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) use ( &$requests ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				++$requests;
				if ( 1 === $requests ) {
					return new WP_Error( 'http_request_failed', 'Timed out.' );
				}

				return [ 'body' => '{"variations":{"some_test":"treatment"},"ttl":7200}' ];
			},
			10,
			3
		);

		$expirations       = [];
		$observed_hooks    = [];
		$record_expiration = static function ( $expiration, $value, $transient ) use ( &$expirations ) {
			$expirations[ $transient ] = $expiration;
			return $expiration;
		};
		$observe_transient = static function ( $hook ) use ( $record_expiration, &$observed_hooks ) {
			if ( 0 === strpos( $hook, 'expiration_of_transient_' ) ) {
				$observed_hooks[ $hook ] = true;
				add_filter( $hook, $record_expiration, PHP_INT_MAX, 3 );
			}
		};

		// The expiration filter also runs when WordPress updates only the timeout of an existing value.
		add_action( 'all', $observe_transient );
		try {
			$failed         = ( new \WCPay\Experimental_Abtest( $participant, 'woocommerce', true ) )->get_variation( 'some_test' );
			$during_backoff = ( new \WCPay\Experimental_Abtest( $participant, 'woocommerce', true ) )->get_variation( 'some_test' );
		} finally {
			remove_action( 'all', $observe_transient );
			foreach ( array_keys( $observed_hooks ) as $hook ) {
				remove_filter( $hook, $record_expiration, PHP_INT_MAX );
			}
		}

		$this->assertSame( 'control', $failed );
		$this->assertSame( 'control', $during_backoff, 'The lookup should use the cached failure before expiry.' );

		// Simulate one minute passing by deleting only the entries due to expire within that window.
		foreach ( $expirations as $transient => $expiration ) {
			if ( $expiration > 0 && $expiration <= 60 ) {
				delete_transient( $transient );
			}
		}

		$after_backoff = ( new \WCPay\Experimental_Abtest( $participant, 'woocommerce', true ) )->get_variation( 'some_test' );
		$this->assertSame( 'treatment', $after_backoff, 'The lookup should recover after the short-lived entries expire.' );
		$this->assertSame( 2, $requests );
	}

	public function test_a_cached_transport_failure_is_not_mistaken_for_an_answer() {
		$this->stub_explat_response( new WP_Error( 'http_request_failed', 'Timed out.' ) );

		// Onboarding_Experiment_Abtest persists assignments, so a cached failure
		// must stay an error for it, exactly like a fresh one.
		$first  = new \WCPay\Onboarding_Experiment_Abtest( 'jetpack:anonG', 'woocommerce', true );
		$second = new \WCPay\Onboarding_Experiment_Abtest( 'jetpack:anonG', 'woocommerce', true );

		$this->assertNull( $first->get_variation( 'some_test' ) );
		$this->assertNull( $second->get_variation( 'some_test' ), 'A cached failure must stay indistinguishable from a fresh one.' );
	}

	public function test_an_undecodable_body_is_treated_as_a_failed_request() {
		$requests = $this->stub_explat_response( '<html>Too many requests</html>' );

		( new \WCPay\Experimental_Abtest( 'jetpack:anonH', 'woocommerce', true ) )->get_variation( 'some_test' );
		( new \WCPay\Experimental_Abtest( 'jetpack:anonH', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame( 1, $requests->count, 'A rate-limiter page is an outage, not an answer, and must back off the same way.' );
	}

	public function test_the_explat_request_shortens_the_default_timeout() {
		$captured = null;

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				$captured = $args;

				return [ 'body' => '{"variations":{},"assignments":{},"ttl":7200}' ];
			},
			10,
			3
		);

		( new \WCPay\Experimental_Abtest( 'jetpack:anonI', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame(
			3,
			$captured['timeout'] ?? null,
			'The request blocks admin page render, so it must not wait the default 5 seconds.'
		);
	}

	public function test_the_explat_request_does_not_use_the_default_wordpress_user_agent() {
		$captured = null;

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$captured ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				$captured = $args;

				return [ 'body' => '{"variations":{},"assignments":{},"ttl":7200}' ];
			},
			10,
			3
		);

		( new \WCPay\Experimental_Abtest( 'jetpack:anonJ', 'woocommerce', true ) )->get_variation( 'some_test' );

		$this->assertSame(
			'WooPayments/' . WCPAY_VERSION_NUMBER,
			$captured['user-agent'] ?? null,
			'The default WordPress user agent is bot-filtered by the ExPlat assigner, so no assignment would ever be created.'
		);
	}

	/**
	 * Short-circuit the ExPlat request with a canned response and count the calls.
	 *
	 * @param string|WP_Error $body Response body, or a WP_Error to simulate a transport failure.
	 * @return object Counter exposing a `count` property.
	 */
	private function stub_explat_response( $body ) {
		$counter = new stdClass();

		$counter->count = 0;

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $body, $counter ) {
				if ( false === strpos( $url, 'experiments/0.1.0/assignments' ) ) {
					return $pre;
				}

				++$counter->count;

				return is_wp_error( $body ) ? $body : [ 'body' => $body ];
			},
			10,
			3
		);

		return $counter;
	}
}
