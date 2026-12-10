<?php
/**
 * Class WC_Payments_Utils_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Exceptions\Amount_Too_Small_Exception;
use WCPay\Exceptions\API_Exception;

/**
 * WC_Payments_Utils unit tests.
 */
class WC_Payments_Utils_Test extends WCPAY_UnitTestCase {

	/**
	 * Restored after each test. A leaked /wp-json/ REQUEST_URI makes
	 * WC()->is_rest_api_request() return true for all later tests.
	 *
	 * @var string|null
	 */
	private $original_request_uri;

	/**
	 * The script registry a Stripe.js loading test replaced, restored in tear_down.
	 *
	 * @var WP_Scripts|null
	 */
	private $original_wp_scripts;

	/**
	 * Whether a test replaced the script registry.
	 *
	 * @var bool
	 */
	private $replaced_wp_scripts = false;

	public function set_up() {
		parent::set_up();

		$this->original_request_uri = $_SERVER['REQUEST_URI'] ?? null;
	}

	public function tear_down() {
		if ( null === $this->original_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->original_request_uri;
		}
		unset( $_REQUEST['rest_route'] );
		remove_all_filters( 'wcpay_enforce_stripe_js_origin' );
		remove_all_filters( 'wcpay_stripe_js_async' );
		wp_deregister_script( 'stripe' );
		if ( $this->replaced_wp_scripts ) {
			$GLOBALS['wp_scripts']     = $this->original_wp_scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original registry.
			$this->replaced_wp_scripts = false;
		}

		parent::tear_down();
	}

	public function test_esc_interpolated_html_returns_raw_string() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'hello world',
			[
				'span' => '<span/>',
			]
		);
		$this->assertEquals( 'hello world', $result );
	}

	public function test_esc_interpolated_html_allows_self_closing_tag_without_attrs() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'line 1<br/>line 2',
			[
				'br' => '<br>',
			]
		);
		$this->assertEquals( 'line 1<br/>line 2', $result );
	}

	public function test_esc_interpolated_html_allows_self_closing_tag_with_attrs() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'this is an image: <img/>.',
			[
				'img' => '<img src="#"/>',
			]
		);
		$this->assertEquals( 'this is an image: <img src="#"/>.', $result );
	}

	public function test_esc_interpolated_html_allows_opening_and_closing_tag_without_attrs() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'here is a <strong>text</strong>: hello',
			[
				'strong' => '<strong>',
			]
		);
		$this->assertEquals( 'here is a <strong>text</strong>: hello', $result );
	}

	public function test_esc_interpolated_html_allows_opening_and_closing_tag_with_attrs() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'click <a>here</a> for a link',
			[
				'a' => '<a href="#"/>',
			]
		);
		$this->assertEquals( 'click <a href="#">here</a> for a link', $result );
	}

	public function test_esc_interpolated_html_allows_custom_map_keys() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'click <foo>here</foo> for a link',
			[
				'foo' => '<a href="abc.def/hello"/>',
			]
		);
		$this->assertEquals( 'click <a href="abc.def/hello">here</a> for a link', $result );
	}

	public function test_esc_interpolated_html_allows_tag_at_the_beginning_of_string() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'<strong>qwerty</strong>uiop',
			[
				'strong' => '<strong/>',
			]
		);
		$this->assertEquals( '<strong>qwerty</strong>uiop', $result );
	}

	public function test_esc_interpolated_html_allows_tag_at_the_end_of_string() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'qwerty<strong>uiop</strong>',
			[
				'strong' => '<strong/>',
			]
		);
		$this->assertEquals( 'qwerty<strong>uiop</strong>', $result );
	}

	public function test_esc_interpolated_html_allows_tag_at_the_beginning_and_end_of_string() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'<strong>qwertyuiop</strong>',
			[
				'strong' => '<strong/>',
			]
		);
		$this->assertEquals( '<strong>qwertyuiop</strong>', $result );
	}

	public function test_esc_interpolated_html_allows_multiple_tags() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'this is <strong>bold text</strong>, this is <a>a link</a>, this is an image <img/>.',
			[
				'strong' => '<strong/>',
				'a'      => '<a href="#">',
				'img'    => '<img src="#">',
			]
		);
		$this->assertEquals( 'this is <strong>bold text</strong>, this is <a href="#">a link</a>, this is an image <img src="#"/>.', $result );
	}

	public function test_esc_interpolated_html_escapes_unrecognized_tags() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'<strong>hello world</strong>',
			[
				'span' => '<span/>',
			]
		);
		$this->assertEquals( '&lt;strong&gt;hello world&lt;/strong&gt;', $result );
	}

	public function test_esc_interpolated_html_escapes_unrecognized_tags_but_allows_defined_tags() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'this is <strong>bold text</strong>, <span>this should not be here</span>, this is <a>a link</a>, this is an image <img/>.',
			[
				'strong' => '<strong/>',
				'a'      => '<a href="#">',
				'img'    => '<img src="#">',
			]
		);
		$this->assertEquals( 'this is <strong>bold text</strong>, &lt;span&gt;this should not be here&lt;/span&gt;, this is <a href="#">a link</a>, this is an image <img src="#"/>.', $result );
	}

	public function test_esc_interpolated_html_does_not_escape_sprintf_placeholders() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'A payment of %1$s was <strong>authorized</strong> using WooPayments (<code>%2$s</code>).',
			[
				'strong' => '<strong/>',
				'code'   => '<code>',
			]
		);
		$this->assertEquals( 'A payment of %1$s was <strong>authorized</strong> using WooPayments (<code>%2$s</code>).', $result );
	}

	public function test_esc_interpolated_html_handles_nested_tags() {
		$result = WC_Payments_Utils::esc_interpolated_html(
			'Hello <strong>there, <em>John Doe</em> <img/></strong>',
			[
				'strong' => '<strong/>',
				'em'     => '<em>',
				'img'    => '<img src="test"/>',
			]
		);
		$this->assertEquals( 'Hello <strong>there, <em>John Doe</em> <img src="test"/></strong>', $result );
	}

	public function test_get_charge_ids_from_search_term_order_returns_charge_id() {
		$charge_id = 'ch_test_charge';

		// Create an order with charge_id to test with.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();

		$result = WC_Payments_Utils::get_charge_ids_from_search_term( 'Order #' . $order->get_id() );
		$this->assertEquals( [ $charge_id ], $result );
	}

	public function test_get_charge_ids_from_search_term_subscription_returns_charge_ids() {
		$charge_ids = [ 'ch_test_charge_1', 'ch_test_charge_2' ];

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) use ( $charge_ids ) {
				$subscription = new WC_Subscription();

				$order1 = WC_Helper_Order::create_order();
				$order1->update_meta_data( '_charge_id', $charge_ids[0] );
				$order1->save();
				$order2 = WC_Helper_Order::create_order();
				$order2->update_meta_data( '_charge_id', $charge_ids[1] );
				$order2->save();
				$subscription->set_related_orders( [ $order1, $order2 ] );

				return $subscription;
			}
		);

		$result = WC_Payments_Utils::get_charge_ids_from_search_term( 'Subscription #123' );
		$this->assertEquals( $charge_ids, $result );
	}

	public function test_get_charge_ids_from_search_term_skips_invalid_terms() {
		$result = WC_Payments_Utils::get_charge_ids_from_search_term( 'invalid term' );
		$this->assertEquals( [], $result );
	}

	public function test_get_charge_ids_from_search_term_handles_invalid_order() {
		$result = WC_Payments_Utils::get_charge_ids_from_search_term( 'Order #897' );
		$this->assertEquals( [], $result );
	}

	public function test_get_charge_ids_from_search_term_handles_invalid_subscription() {
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) {
				return false;
			}
		);
		$result = WC_Payments_Utils::get_charge_ids_from_search_term( 'Subscription #897' );
		$this->assertEquals( [], $result );
	}

	public function test_map_search_orders_to_charge_ids() {
		$charge_id = 'ch_test_charge';
		// Create an order with charge_id to test with.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();

		$result = WC_Payments_Utils::map_search_orders_to_charge_ids( [ 'First term', "Order #{$order->get_id()}", 'Another term' ] );
		$this->assertEquals( [ 'First term', $charge_id, 'Another term' ], $result );
	}

	public function test_map_search_orders_to_charge_ids_subscription_term() {
		$charge_ids = [ 'ch_test_charge_1', 'ch_test_charge_2' ];

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) use ( $charge_ids ) {
				$subscription = new WC_Subscription();

				$order1 = WC_Helper_Order::create_order();
				$order1->update_meta_data( '_charge_id', $charge_ids[0] );
				$order1->save();
				$order2 = WC_Helper_Order::create_order();
				$order2->update_meta_data( '_charge_id', $charge_ids[1] );
				$order2->save();
				$subscription->set_related_orders( [ $order1, $order2 ] );

				return $subscription;
			}
		);

		$result = WC_Payments_Utils::map_search_orders_to_charge_ids( [ 'First term', 'Subscription #123', 'Another term' ] );
		$this->assertEquals( [ 'First term', $charge_ids[0], $charge_ids[1], 'Another term' ], $result );
	}

	public function test_redact_array_redacts() {
		$array          = [
			'nice_key1' => 123,
			'nice_key2' => [
				'nested_nice_key' => 456,
				'nested_bad_key'  => 'hello',
			],
			'bad_key1'  => 'test',
			'bad_key2'  => [
				'nested_key' => 'foo',
			],
		];
		$keys_to_redact = [ 'nested_bad_key', 'bad_key1', 'bad_key2' ];

		$expected = [
			'nice_key1' => 123,
			'nice_key2' => [
				'nested_nice_key' => 456,
				'nested_bad_key'  => '(redacted)',
			],
			'bad_key1'  => '(redacted)',
			'bad_key2'  => '(redacted)',
		];

		$result = WC_Payments_Utils::redact_array( $array, $keys_to_redact );

		$this->assertEquals( $expected, $result );
	}

	public function test_redact_array_handles_recursion() {
		$array              = [
			'test' => 'test',
		];
		$array['recursive'] = &$array;

		$result = WC_Payments_Utils::redact_array( $array, [] );

		$node = $result;
		for ( $i = 0; $i < WC_Payments_Utils::MAX_ARRAY_DEPTH; $i++ ) {
			$node = $node['recursive'];
		}

		$this->assertEquals(
			'(recursion limit reached)',
			$node
		);
	}

	public function test_redact_array_handles_non_arrays() {
		$array = [
			'object'  => new stdClass(),
			'integer' => 123,
			'float'   => 1.23,
			'string'  => 'test',
			'boolean' => true,
			'null'    => null,
		];

		$expected = [
			'object'  => 'stdClass()',
			'integer' => 123,
			'float'   => 1.23,
			'string'  => 'test',
			'boolean' => true,
			'null'    => null,
		];

		$result = WC_Payments_Utils::redact_array( $array, [] );

		$this->assertEquals( $expected, $result );
	}

	public function test_array_map_recursive_maps_multidimensional() {
		$array = [
			'value0',
			'key1' => 'value1',
			'value2',
			'key2' => [
				'key3' => 'value3',
				'key4' => [
					'key5' => 'value5',
				],
				[
					'key6' => 'value6',
					[
						'key7' => 'value7',
					],
				],
			],
			[
				'key8' => 'value8',
				[
					'key9' => 'value9',
				],
			],
		];

		$expected = [
			'value0_modified',
			'key1' => 'value1_modified',
			'value2_modified',
			'key2' => [
				'key3' => 'value3_modified',
				'key4' => [
					'key5' => 'value5_modified',
				],
				[
					'key6' => 'value6_modified',
					[
						'key7' => 'value7_modified',
					],
				],
			],
			[
				'key8' => 'value8_modified',
				[
					'key9' => 'value9_modified',
				],
			],
		];

		$result = WC_Payments_Utils::array_map_recursive(
			$array,
			function ( $value ) {
				return $value . '_modified';
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_map_recursive_maps_singledimensional() {
		$array = [
			'value0',
			'key1' => 'value1',
			'value2',
		];

		$expected = [
			'value0_modified',
			'key1' => 'value1_modified',
			'value2_modified',
		];

		$result = WC_Payments_Utils::array_map_recursive(
			$array,
			function ( $value ) {
				return $value . '_modified';
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_map_recursive_maps_empty_array() {
		$array = [];

		$expected = [];

		$result = WC_Payments_Utils::array_map_recursive(
			$array,
			function ( $value ) {
				return $value . '_modified';
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_map_recursive_maps_empty_array_with_keys() {
		$array = [
			'key1' => [],
			'key2' => [],
			'key3' => [
				'key4' => [],
			],
		];

		$expected = [
			'key1' => [],
			'key2' => [],
			'key3' => [
				'key4' => [],
			],
		];

		$result = WC_Payments_Utils::array_map_recursive(
			$array,
			function ( $value ) {
				return $value . '_modified';
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_filter_recursive_filters_multidimensional() {
		$array = [
			0      => 'value0',
			'key1' => 'value1',
			1      => 'to_be_removed',
			'key2' => [
				'key3' => 'to_be_removed',
				'key4' => [ // This should also be removed.
					'key5' => 'to_be_removed',
				],
				[
					'key6' => 'value6',
					[ 'key7' => 'to_be_removed' ], // The entire array should be removed.
				],
			],
			99     => [
				'key8' => 'value8',
				[
					'key9' => 'value9',
				],
			],
		];

		$expected = [
			0      => 'value0',
			'key1' => 'value1',
			'key2' => [
				[
					'key6' => 'value6',
				],
			],
			99     => [
				'key8' => 'value8',
				[
					'key9' => 'value9',
				],
			],
		];

		$result = WC_Payments_Utils::array_filter_recursive(
			$array,
			function ( $value ) {
				return 'to_be_removed' !== $value;
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_filter_recursive_filters_singledimensional() {
		$array = [
			0      => 'value0',
			'key1' => 'value1',
			1      => 'to_be_removed',
			'key2' => 'to_be_removed',
			99     => 'value3',
		];

		$expected = [
			0      => 'value0',
			'key1' => 'value1',
			99     => 'value3',
		];

		$result = WC_Payments_Utils::array_filter_recursive(
			$array,
			function ( $value ) {
				return 'to_be_removed' !== $value;
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_filter_recursive_filters_without_callback() {
		$array = [
			0      => 'value0',
			'key1' => true,
			1      => '',
			'key2' => null,
			'key3' => false,
			99     => 'value3',
			'0',
			0,
			[],
			'key4' => [],
			200    => [ true, false, 0, '', null ],
			201    => [
				0 => false,
				3 => [],
				7 => [
					'key5' => false,
					'key6' => [],
					'key7' => '1',
				],
			],
		];

		// All non-truthy values are removed.
		$expected = [
			0      => 'value0',
			'key1' => true,
			99     => 'value3',
			200    => [ true ],
			201    => [
				7 => [
					'key7' => '1',
				],
			],
		];

		$result = WC_Payments_Utils::array_filter_recursive( $array );

		$this->assertSame( $expected, $result );
	}

	public function test_array_filter_recursive_filters_empty_array() {
		$array = [];

		$expected = [];

		$result = WC_Payments_Utils::array_filter_recursive(
			$array,
			function ( $value ) {
				return 'to_be_removed' !== $value;
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_filter_recursive_filters_empty_array_with_keys() {
		$array = [
			'key1' => [],
			'key2' => [],
			'key3' => [
				'key4' => [],
			],
		];

		$expected = [];

		$result = WC_Payments_Utils::array_filter_recursive(
			$array,
			function ( $value ) {
				return 'to_be_removed' !== $value;
			}
		);

		$this->assertSame( $expected, $result );
	}

	public function test_array_merge_recursive_distinct_merges() {
		$a1 = [
			88    => 1,
			'foo' => 2,
			'bar' => [],
			'x'   => 5,
			'z'   => [
				6,
				'm' => 'hi',
			],
		];
		$a2 = [
			99    => 7,
			'foo' => [],
			'bar' => 9,
			'y'   => 10,
			'z'   => [
				'm' => 'bye',
				11,
			],
		];
		$a3 = [
			'z' => [
				6,
				'm' => 'final',
			],
		];

		$expected = [
			88    => 1,
			'foo' => [ 2 ],
			'bar' => [ 9 ],
			'x'   => 5,
			'z'   => [
				6,
				'm' => 'final',
				11,
			],
			7,
			'y'   => 10,
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2, $a3 );

		$this->assertSame( $expected, $result );
	}

	public function test_array_merge_recursive_distinct_two_string_keyed_arrays() {
		$a1 = [
			'key1' => 'value1',
			'key2' => [
				'key2_1' => 'value2',
				'key2_2' => null,
				'key2_3' => 'value22',
			],
			'key3' => [
				'key3_1' => 'value3',
			],
			'foo'  => [
				'bar' => [
					'baz' => 1,
				],
			],
		];
		$a2 = [
			'key1' => null,
			'key2' => [
				'key2_1' => null,
				'key2_2' => 'value',
				'key2_3' => 'value22_modified',
			],
			'key3' => [
				'key3_1' => 'value3_modified',
			],
			'foo'  => [
				'bar' => [
					'baz' => 2,
				],
			],
		];

		$expected = [
			'key1' => 'value1',
			'key2' => [
				'key2_1' => 'value2',
				'key2_2' => 'value',
				'key2_3' => 'value22_modified',
			],
			'key3' => [
				'key3_1' => 'value3_modified',
			],
			'foo'  => [
				'bar' => [
					'baz' => 2,
				],
			],
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2 );

		$this->assertSame( $expected, $result );
	}

	public function test_array_merge_recursive_distinct_with_scalar() {
		$a1 = [
			'key1' => 'value1',
		];
		$a2 = 'scalar';

		$expected = [
			'key1' => 'value1',
			'scalar',
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2 );

		$this->assertEquals( $expected, $result );

		$a1 = 'scalar';
		$a2 = [
			'key1' => 'value1',
			'key3' => [
				'key3_1' => 'value3',
			],
		];

		$expected = [
			'scalar',
			'key1' => 'value1',
			'key3' => [
				'key3_1' => 'value3',
			],
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2 );

		$this->assertEquals( $expected, $result );

		$a1 = 'scalar1';
		$a2 = 2;

		$expected = [
			'scalar1',
			2,
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2 );

		$this->assertSame( $expected, $result );
	}

	public function test_array_merge_recursive_distinct_null_entries() {
		$a1 = [
			'key1' => 'value1',
			'key2' => [
				'key2_1' => 'value2',
				'key2_2' => null,
			],
			'foo'  => [
				'b'   => null,
				'bar' => [
					'baz' => 1,
				],
			],
			'value3',
		];
		$a2 = [
			'key1' => null,
			'key2' => [
				'key2_1' => null,
				'key2_2' => 'value',
			],
			null,
			null,
			'foo'  => [
				'ba'     => null,
				'bar'    => [
					'baz'    => null,
					'bazzzz' => null,
				],
				'barrrr' => null,
			],
			'key3' => null,
			null,
		];

		$expected = [
			'key1' => 'value1',
			'key2' => [
				'key2_1' => 'value2',
				'key2_2' => 'value',
			],
			'foo'  => [
				'b'      => null,
				'bar'    => [
					'baz'    => 1,
					'bazzzz' => null,
				],
				'ba'     => null,
				'barrrr' => null,
			],
			'value3',
			'key3' => null,
		];

		$result = WC_Payments_Utils::array_merge_recursive_distinct( $a1, $a2 );

		$this->assertSame( $expected, $result );
	}

	public function test_get_order_intent_currency() {
		$order = WC_Helper_Order::create_order();

		$this->assertEquals( WC_Payments_Utils::get_order_intent_currency( $order ), $order->get_currency() );

		WC_Payments_Utils::set_order_intent_currency( $order, 'EUR' );
		$this->assertEquals( WC_Payments_Utils::get_order_intent_currency( $order ), 'EUR' );
	}

	public function test_prepare_amount() {
		$this->assertEquals( 24500, WC_Payments_Utils::prepare_amount( 245 ) );
		$this->assertEquals( 10000, WC_Payments_Utils::prepare_amount( 100, 'USD' ) );
		$this->assertEquals( 100, WC_Payments_Utils::prepare_amount( 100, 'JPY' ) );
		$this->assertEquals( 500, WC_Payments_Utils::prepare_amount( 500, 'jpy' ) );
	}

	public function test_interpret_stripe_amount() {
		$this->assertEquals( 1, WC_Payments_Utils::interpret_stripe_amount( 100 ) );
		$this->assertEquals( 1, WC_Payments_Utils::interpret_stripe_amount( 100, 'usd' ) );
		$this->assertEquals( 1, WC_Payments_Utils::interpret_stripe_amount( 100, 'eur' ) );
		$this->assertEquals( 100, WC_Payments_Utils::interpret_stripe_amount( 100, 'jpy' ) );
		$this->assertEquals( 100, WC_Payments_Utils::interpret_stripe_amount( 100, 'bif' ) );
	}

	public function test_interpret_stripe_exchange_rate() {
		$this->assertEquals( 1.00, WC_Payments_Utils::interpret_string_exchange_rate( 1.00, 'USD', 'USD' ) );
		$this->assertEquals( 0.63, WC_Payments_Utils::interpret_string_exchange_rate( 0.63, 'USD', 'EUR' ) );
		$this->assertEquals( 0.63, WC_Payments_Utils::interpret_string_exchange_rate( 0.0063, 'USD', 'JPY' ) );
		$this->assertEquals( 0.0063, WC_Payments_Utils::interpret_string_exchange_rate( 0.63, 'JPY', 'USD' ) );
	}

	public function test_is_zero_decimal_currency() {
		$this->assertEquals( false, WC_Payments_Utils::is_zero_decimal_currency( 'usd' ) );
		$this->assertEquals( false, WC_Payments_Utils::is_zero_decimal_currency( 'USD' ) );
		$this->assertEquals( true, WC_Payments_Utils::is_zero_decimal_currency( 'jpy' ) );
		$this->assertEquals( true, WC_Payments_Utils::is_zero_decimal_currency( 'JPY' ) );
	}

	public function test_it_returns_is_payment_settings_page_for_main_settings_page() {
		global $current_section, $current_tab;

		$this->set_is_admin( true );
		$current_section = 'woocommerce_payments';
		$current_tab     = 'checkout';

		$this->assertTrue( WC_Payments_Utils::is_payments_settings_page() );
	}

	public function test_it_returns_is_payment_settings_page_for_payment_method_settings_page() {
		global $current_section, $current_tab;

		$this->set_is_admin( true );
		$current_section = 'woocommerce_payments_foo';
		$current_tab     = 'checkout';

		$this->assertTrue( WC_Payments_Utils::is_payments_settings_page() );
	}

	/**
	 * @dataProvider not_payment_settings_page_conditions_provider
	 */
	public function test_it_returns_it_is_not_payment_settings_page( $is_admin, $section, $tab ) {
		global $current_section, $current_tab;

		$this->set_is_admin( $is_admin );
		$current_section = $section;
		$current_tab     = $tab;

		$this->assertFalse( WC_Payments_Utils::is_payments_settings_page() );
	}

	public function test_convert_to_stripe_locale() {
		$result = WC_Payments_Utils::convert_to_stripe_locale( 'en_GB' );
		$this->assertEquals( 'en-GB', $result );

		$result = WC_Payments_Utils::convert_to_stripe_locale( 'fr_FR' );
		$this->assertEquals( 'fr', $result );

		$result = WC_Payments_Utils::convert_to_stripe_locale( 'fr_CA' );
		$this->assertEquals( 'fr-CA', $result );

		$result = WC_Payments_Utils::convert_to_stripe_locale( 'es_UY' );
		$this->assertEquals( 'es', $result );
	}

	public function not_payment_settings_page_conditions_provider(): array {
		return [
			'is_admin() is false'                 => [ false, 'woocommerce_payments_foo', 'checkout' ],
			'section is not woocommerce_payments' => [ true, 'foo', 'checkout' ],
			'tab is not checkout'                 => [ true, 'woocommerce_payments', 'shipping' ],
		];
	}

	/**
	 * @param bool $is_admin
	 */
	private function set_is_admin( bool $is_admin ) {
		global $current_screen;

		if ( ! $is_admin ) {
			$current_screen = null; // phpcs:ignore: WordPress.WP.GlobalVariablesOverride.Prohibited
			return;
		}

		// phpcs:ignore: WordPress.WP.GlobalVariablesOverride.Prohibited
		$current_screen = $this->getMockBuilder( \stdClass::class )
			->setMethods( [ 'in_admin' ] )
			->getMock();

		$current_screen->method( 'in_admin' )->willReturn( $is_admin );
	}

	public function test_get_cached_minimum_amount_returns_amount() {
		// Note: WP stores options as strings.
		set_transient( 'wcpay_minimum_amount_usd', '500', DAY_IN_SECONDS );
		$result = WC_Payments_Utils::get_cached_minimum_amount( 'usd' );
		$this->assertSame( 500, $result );
	}

	public function test_get_cached_minimum_amount_returns_null_without_cache() {
		delete_transient( 'wcpay_minimum_amount_usd' );
		$result = WC_Payments_Utils::get_cached_minimum_amount( 'usd' );
		$this->assertNull( $result );
	}

	public function test_get_last_refund_from_order_id_returns_only_the_latest_refund_for_that_order() {
		$order = new WC_Order();
		$order->save();
		$order_without_refunds = new WC_Order();
		$order_without_refunds->save();

		wc_create_refund( [ 'order_id' => $order->get_id() ] );
		$latest_refund = wc_create_refund( [ 'order_id' => $order->get_id() ] );

		$result                 = WC_Payments_Utils::get_last_refund_from_order_id( $order->get_id() );
		$result_without_refunds = WC_Payments_Utils::get_last_refund_from_order_id( $order_without_refunds->get_id() );

		$this->assertSame( $latest_refund->get_id(), $result->get_id() );
		$this->assertNull( $result_without_refunds );
	}

	/**
	 * @dataProvider provider_get_currency_format_for_wc_price
	 */
	public function test_get_currency_format_for_wc_price( string $currency, array $expected ) {
		$result = WC_Payments_Utils::get_currency_format_for_wc_price( $currency );
		$this->assertSame( $expected, $result );
	}

	public function provider_get_currency_format_for_wc_price(): array {
		$usd_format = [
			'price_format'       => '%1$s%2$s',
			'thousand_separator' => ',',
			'decimal_separator'  => '.',
			'decimals'           => 2,
			'currency'           => 'USD',
		];

		$eur_format = [
			'price_format'       => '%2$s %1$s',
			'thousand_separator' => '.',
			'decimal_separator'  => ',',
			'decimals'           => 2,
			'currency'           => 'EUR',
		];

		// Decimal currency.
		$vnd_format = [
			'price_format'       => '%2$s %1$s',
			'thousand_separator' => '.',
			'decimal_separator'  => ',',
			'decimals'           => 0,
			'currency'           => 'VND',
		];

		return [
			'USD'                                          => [ 'usd', $usd_format ],
			'EUR with lowercase code'                      => [ 'eur', $eur_format ],
			'EUR with uppercase code'                      => [ 'EUR', $eur_format ],
			'VND with lowercase code'                      => [ 'vnd', $vnd_format ],
			'VND with uppercase code'                      => [ 'VND', $vnd_format ],
			'Not existing code falling back to USD format' => [ 'not_exist', array_merge( $usd_format, [ 'currency' => 'NOT_EXIST' ] ) ],
		];
	}

	/**
	 * @dataProvider provider_format_currency
	 */
	public function test_format_currency( float $amount, string $currency, string $expected ) {
		$result = WC_Payments_Utils::format_currency( $amount, $currency );
		$this->assertSame( $expected, $result );
	}

	public function provider_format_currency(): array {
		return [
			'US dollar'                      => [ 123.456, 'USD', '$123.46' ],
			'US dollar with negative amount' => [ -123.456, 'USD', '-$123.46' ],
			'Euro'                           => [ 12000, 'EUR', '12.000,00 €' ],
			'CHF - no currency symbol'       => [ 123, 'CHF', 'CHF 123.00' ],
			'VND - decimal currency'         => [ 123456, 'VND', '123.456 ₫' ],
		];
	}

	/**
	 * @dataProvider provider_format_explicit_currency
	 */
	public function test_format_explicit_currency( float $amount, string $currency, bool $skip_symbol, array $custom_format, string $expected ) {
		$result = WC_Payments_Utils::format_explicit_currency( $amount, $currency, $skip_symbol, $custom_format );
		$this->assertSame( $expected, $result );
	}

	public function provider_format_explicit_currency(): array {
		return [
			'US dollar - skip symbol'                  => [ 123.456, 'USD', true, [], '123.46 USD' ],
			'US dollar - not skip symbol'              => [ 123.456, 'USD', false, [], '$123.46 USD' ],
			'US dollar with custom decimal'            => [ 123.456, 'USD', true, [ 'decimals' => 5 ], '123.45600 USD' ],
			'Euro - skip symbol'                       => [ 12000, 'EUR', true, [], '12.000,00 EUR' ],
			'Euro - not skip symbol'                   => [ 12000, 'EUR', false, [], '12.000,00 € EUR' ],
			'VND (decimal currency) - skip symbol'     => [ 123456, 'VND', true, [], '123.456 VND' ],
			'VND (decimal currency) - not skip symbol' => [ 123456, 'VND', false, [], '123.456 ₫ VND' ],
		];
	}

	public function test_get_filtered_error_status_code_with_exception() {
		$this->assertSame( 400, WC_Payments_Utils::get_filtered_error_status_code( new Exception( 'Just an exception' ) ) );
	}

	public function test_get_filtered_error_status_code_with_api_exception() {
		$this->assertSame( 401, WC_Payments_Utils::get_filtered_error_status_code( new \WCPay\Exceptions\API_Exception( 'Error: Your card has insufficient funds.', 'card_declined', 401 ) ) );
	}

	public function test_get_filtered_error_status_code_with_api_exception_and_402_status() {
		$this->assertSame( 400, WC_Payments_Utils::get_filtered_error_status_code( new \WCPay\Exceptions\API_Exception( 'Error: Your card was declined.', 'card_declined', 402 ) ) );
	}

	public function test_is_store_api_request_with_store_api_request() {
		$_SERVER['REQUEST_URI'] = '/index.php';
		$_REQUEST['rest_route'] = '/wc/store/v1/checkout';

		$this->assertTrue( WC_Payments_Utils::is_store_api_request() );

		unset( $_REQUEST['rest_route'] );
	}

	public function test_is_store_api_request_with_another_request() {
		$_SERVER['REQUEST_URI'] = '/index.php';

		$this->assertFalse( WC_Payments_Utils::is_store_api_request() );

		unset( $_REQUEST['rest_route'] );
	}

	public function test_is_store_api_request_with_malformed_url() {
		$_SERVER['REQUEST_URI'] = '///wp-json/wc/store/v1/checkout';

		$this->assertFalse( WC_Payments_Utils::is_store_api_request() );
	}

	public function test_is_store_api_request_with_url_with_no_path() {
		$_SERVER['REQUEST_URI'] = '?something';
		$this->assertFalse( WC_Payments_Utils::is_store_api_request() );

		$_SERVER['REQUEST_URI'] = '';
		$this->assertFalse( WC_Payments_Utils::is_store_api_request() );
	}

	public function test_is_store_api_request_with_multisite_subdirectory() {
		// Test multisite subdirectory setup where the path includes the site subdirectory.
		$_SERVER['REQUEST_URI'] = '/child-1/wp-json/wc/store/v1/cart/add-item';
		$this->assertTrue( WC_Payments_Utils::is_store_api_request() );

		// Test multisite subdirectory with non-store API endpoint.
		$_SERVER['REQUEST_URI'] = '/child-1/wp-json/wp/v2/posts';
		$this->assertFalse( WC_Payments_Utils::is_store_api_request() );

		// Test deeply nested subdirectory.
		$_SERVER['REQUEST_URI'] = '/network/child-site/wp-json/wc/store/v1/cart';
		$this->assertTrue( WC_Payments_Utils::is_store_api_request() );
	}

	public function test_is_any_bnpl_supporting_country() {
		// Test supported country and currency combination (US with USD).
		$this->assertTrue(
			WC_Payments_Utils::is_any_bnpl_supporting_country(
				[ 'afterpay_clearpay', 'klarna' ],
				'US',
				'USD'
			)
		);

		// Test unsupported country and currency combination.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_supporting_country(
				[ 'afterpay_clearpay', 'klarna' ],
				'CN',
				'CNY'
			)
		);

		// Test with empty enabled methods.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_supporting_country(
				[],
				'US',
				'USD'
			)
		);
	}

	public function test_is_any_bnpl_method_available() {
		// Price within range for Afterpay/Clearpay in the US.
		$this->assertTrue(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay' ],
				'US',
				'USD',
				100
			)
		);

		// Price within range for Klarna in the US.
		$this->assertTrue(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'klarna' ],
				'US',
				'USD',
				500
			)
		);

		// Price below minimum for all methods.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay', 'klarna', 'affirm' ],
				'US',
				'USD',
				0.50
			)
		);

		// Price above maximum for all methods.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay', 'klarna', 'affirm' ],
				'US',
				'USD',
				4000000
			)
		);

		// Unsupported country.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay', 'klarna', 'affirm' ],
				'RU',
				'RUB',
				100
			)
		);

		// Unsupported currency.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay', 'klarna', 'affirm' ],
				'US',
				'JPY',
				100
			)
		);

		// Empty enabled methods array.
		$this->assertFalse(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[],
				'US',
				'USD',
				100
			)
		);

		// Different country, same currency (Afterpay/Clearpay in Canada).
		$this->assertTrue(
			WC_Payments_Utils::is_any_bnpl_method_available(
				[ 'afterpay_clearpay' ],
				'CA',
				'CAD',
				100
			)
		);
	}

	/**
	 * @dataProvider provider_get_dispute_reason_description
	 */
	public function test_get_dispute_reason_description( string $reason, string $expected ) {
		$result = WC_Payments_Utils::get_dispute_reason_description( $reason );
		$this->assertEquals( $expected, $result );
	}

	public function provider_get_dispute_reason_description(): array {
		return [
			'bank_cannot_process'       => [ 'bank_cannot_process', 'Bank cannot process' ],
			'check_returned'            => [ 'check_returned', 'Check returned' ],
			'credit_not_processed'      => [ 'credit_not_processed', 'Credit not processed' ],
			'customer_initiated'        => [ 'customer_initiated', 'Customer initiated' ],
			'debit_not_authorized'      => [ 'debit_not_authorized', 'Debit not authorized' ],
			'duplicate'                 => [ 'duplicate', 'Duplicate' ],
			'fraudulent'                => [ 'fraudulent', 'Transaction unauthorized' ],
			'incorrect_account_details' => [ 'incorrect_account_details', 'Incorrect account details' ],
			'insufficient_funds'        => [ 'insufficient_funds', 'Insufficient funds' ],
			'product_not_received'      => [ 'product_not_received', 'Product not received' ],
			'product_unacceptable'      => [ 'product_unacceptable', 'Product unacceptable' ],
			'subscription_canceled'     => [ 'subscription_canceled', 'Subscription canceled' ],
			'unrecognized'              => [ 'unrecognized', 'Unrecognized' ],
			'noncompliant'              => [ 'noncompliant', 'Non-compliant' ],
			'general'                   => [ 'general', 'General' ],
			'default case'              => [ 'unknown_reason', 'General' ],
		];
	}

	/**
	 * Test that get_localized_messages returns an array of known Stripe error codes.
	 */
	public function test_get_localized_messages_returns_expected_keys() {
		$messages = WC_Payments_Utils::get_localized_messages();

		$this->assertIsArray( $messages );

		// Verify a subset of expected keys exist.
		$expected_keys = [
			'expired_card',
			'card_declined',
			'incorrect_cvc',
			'insufficient_funds',
			'processing_error',
			'incorrect_number',
			'invalid_expiry_year',
		];

		foreach ( $expected_keys as $key ) {
			$this->assertArrayHasKey( $key, $messages, "Missing expected error code: $key" );
			$this->assertNotEmpty( $messages[ $key ], "Empty message for error code: $key" );
		}
	}

	/**
	 * Test that get_localized_messages is filterable via wcpay_localized_messages.
	 */
	public function test_get_localized_messages_is_filterable() {
		$filter = function ( $messages ) {
			$messages['custom_error'] = 'Custom error message';
			return $messages;
		};

		add_filter( 'wcpay_localized_messages', $filter );
		$messages = WC_Payments_Utils::get_localized_messages();
		remove_filter( 'wcpay_localized_messages', $filter );

		$this->assertArrayHasKey( 'custom_error', $messages );
		$this->assertEquals( 'Custom error message', $messages['custom_error'] );
	}

	/**
	 * Test that a card error with a known error code returns the localized message.
	 */
	public function test_get_filtered_error_message_card_error_known_code_returns_localized() {
		$exception = new API_Exception(
			'Error: Your card has expired.',
			'expired_card',
			400,
			'card_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'Error: Your card has expired.', $result );
	}

	/**
	 * Test that a card_declined error with a known decline_code returns the localized message.
	 *
	 * Stripe returns some decline reasons (e.g. insufficient_funds) as decline_code
	 * with error.code = "card_declined". The lookup must check decline_code as a fallback.
	 */
	public function test_get_filtered_error_message_card_declined_with_known_decline_code_returns_localized() {
		// API_Exception constructor: message, error_code, http_code, error_type, decline_code.
		$exception = new API_Exception(
			'Error: Your card has insufficient funds.',
			'card_declined',
			400,
			'card_error',
			'insufficient_funds'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'Error: Your card has insufficient funds.', $result );
	}

	/**
	 * Test that a card_declined error with authentication_required decline_code returns a specific message.
	 */
	public function test_get_filtered_error_message_card_declined_with_authentication_required_returns_localized() {
		$exception = new API_Exception(
			'Error: Your card was declined.',
			'card_declined',
			400,
			'card_error',
			'authentication_required'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'Error: Your card was declined because additional authentication is required. Please contact your card issuer or try a different payment method.', $result );
	}

	/**
	 * Test that a card_declined error with an unknown decline_code returns the card_declined localized message.
	 */
	public function test_get_filtered_error_message_card_declined_with_unknown_decline_code_returns_card_declined() {
		$exception = new API_Exception(
			'Error: Your card was declined.',
			'card_declined',
			400,
			'card_error',
			'unknown_decline_reason'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'Error: Your card was declined.', $result );
	}

	/**
	 * Test that a card error with an unknown error code falls back to the raw message.
	 */
	public function test_get_filtered_error_message_card_error_unknown_code_returns_raw() {
		$exception = new API_Exception(
			'Error: Some unknown card error.',
			'unknown_card_code',
			400,
			'card_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'Error: Some unknown card error.', $result );
	}

	/**
	 * Test that a non-card API error still returns the generic message.
	 */
	public function test_get_filtered_error_message_non_card_error_returns_generic() {
		$exception = new API_Exception(
			'Error: Some API error.',
			'some_api_error',
			400,
			'api_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( "We're not able to process this request. Please refresh the page and try again.", $result );
	}

	/**
	 * Test that the incorrect_zip card error still returns the custom postal code message.
	 */
	public function test_get_filtered_error_message_incorrect_zip_returns_custom_message() {
		$exception = new API_Exception(
			'Error: Zip code validation failed.',
			'incorrect_zip',
			400,
			'card_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		$this->assertEquals( 'We couldn' . "\xE2\x80\x99" . 't verify the postal code in your billing address. Make sure the information is current with your card issuing bank and try again.', $result );
	}

	/**
	 * Test that incorrect_zip with blocked_by_fraud_rules preserves raw message.
	 */
	public function test_get_filtered_error_message_incorrect_zip_blocked_by_fraud_returns_raw() {
		$exception = new API_Exception(
			'Error: Zip code validation failed.',
			'incorrect_zip',
			400,
			'card_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception, true );

		$this->assertEquals( 'Error: Zip code validation failed.', $result );
	}

	/**
	 * Test that the wcpay_localized_messages filter can override messages in get_filtered_error_message.
	 */
	public function test_get_filtered_error_message_respects_filter() {
		$filter = function ( $messages ) {
			$messages['expired_card'] = 'Custom: card expired';
			return $messages;
		};

		add_filter( 'wcpay_localized_messages', $filter );

		$exception = new API_Exception(
			'Error: Your card has expired.',
			'expired_card',
			400,
			'card_error'
		);

		$result = WC_Payments_Utils::get_filtered_error_message( $exception );

		remove_filter( 'wcpay_localized_messages', $filter );

		$this->assertEquals( 'Error: Custom: card expired', $result );
	}

	public function test_get_card_brand_display_name_maps_terminal_specific_brands() {
		$this->assertSame( 'eftpos', WC_Payments_Utils::get_card_brand_display_name( 'eftpos_au' ) );
		$this->assertSame( 'Cartes Bancaires', WC_Payments_Utils::get_card_brand_display_name( 'cartes_bancaires' ) );
	}

	public function test_get_terminal_card_brand_asset_name_maps_terminal_specific_brands() {
		$this->assertSame( 'eftpos_au', WC_Payments_Utils::get_terminal_card_brand_asset_name( 'eftpos_au' ) );
		$this->assertSame( 'cartes_bancaires', WC_Payments_Utils::get_terminal_card_brand_asset_name( 'cartes_bancaires' ) );
		$this->assertSame( '', WC_Payments_Utils::get_terminal_card_brand_asset_name( 'visa' ) );
	}

	public function test_get_terminal_card_brand_icon_base64_returns_existing_asset_contents() {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$expected = base64_encode( file_get_contents( WCPAY_ABSPATH . 'assets/images/cards/eftpos_au.svg' ) );

		$this->assertSame( $expected, WC_Payments_Utils::get_terminal_card_brand_icon_base64( 'eftpos_au' ) );
	}

	public function test_get_terminal_card_display_brand_prefers_supported_networks() {
		$this->assertSame(
			'eftpos_au',
			WC_Payments_Utils::get_terminal_card_display_brand(
				[
					'brand'   => 'visa',
					'network' => 'eftpos_au',
				]
			)
		);
	}

	public function test_get_terminal_card_display_brand_uses_brand_for_unsupported_networks() {
		$this->assertSame(
			'visa',
			WC_Payments_Utils::get_terminal_card_display_brand(
				[
					'brand'   => 'visa',
					'network' => 'unsupported_network',
				]
			)
		);
	}

	public function test_get_terminal_card_display_name_maps_selected_brand() {
		$this->assertSame(
			'eftpos',
			WC_Payments_Utils::get_terminal_card_display_name(
				[
					'brand'   => 'visa',
					'network' => 'eftpos_au',
				]
			)
		);
	}

	/**
	 * @dataProvider provider_get_dev_mode_reason
	 */
	public function test_get_dev_mode_reason( array $triggers, string $expected ) {
		$this->assertSame( $expected, WC_Payments_Utils::get_dev_mode_reason( $triggers ) );
	}

	public function provider_get_dev_mode_reason(): array {
		return [
			'WCPAY_DEV_MODE constant'      => [
				[ 'WCPAY_DEV_MODE' ],
				'The WCPAY_DEV_MODE constant is set.',
			],
			'staging environment'          => [
				[ 'WP_ENVIRONMENT_TYPE=staging' ],
				'This site is set up as a staging site.',
			],
			'development environment'      => [
				[ 'WP_ENVIRONMENT_TYPE=development' ],
				'This site is set up as a development site.',
			],
			'WP_DEVELOPMENT_MODE constant' => [
				[ 'WP_DEVELOPMENT_MODE=plugin' ],
				'The WP_DEVELOPMENT_MODE constant is set.',
			],
			'wcpay_dev_mode filter'        => [
				[ 'wcpay_dev_mode filter' ],
				'A plugin or custom code turned it on using the wcpay_dev_mode filter.',
			],
			'first of several triggers'    => [
				[ 'WCPAY_DEV_MODE', 'WP_ENVIRONMENT_TYPE=staging' ],
				'The WCPAY_DEV_MODE constant is set.',
			],
			'mode switched on in code'     => [
				[ 'manual' ],
				'',
			],
			'no triggers'                  => [
				[],
				'',
			],
		];
	}

	public function test_register_stripe_js_adds_no_inline_flag_by_default() {
		WC_Payments_Utils::register_stripe_js();

		$this->assertFalse( wp_scripts()->get_data( 'stripe', 'before' ) );
	}

	public function test_register_stripe_js_adds_the_inline_flag_once_when_the_filter_returns_false() {
		add_filter( 'wcpay_enforce_stripe_js_origin', '__return_false' );

		WC_Payments_Utils::register_stripe_js();
		WC_Payments_Utils::register_stripe_js();

		$this->assertSame(
			[ 'window.wcpayStripeJsOriginCheckDisabled = true;' ],
			array_values( array_filter( wp_scripts()->get_data( 'stripe', 'before' ) ) )
		);
	}

	public function test_register_stripe_js_adds_the_inline_flag_to_a_handle_another_plugin_registered() {
		wp_register_script( 'stripe', 'https://js.stripe.com/clover/stripe.js', [], '1.0', true );
		add_filter( 'wcpay_enforce_stripe_js_origin', '__return_false' );

		WC_Payments_Utils::register_stripe_js();

		$this->assertContains(
			'window.wcpayStripeJsOriginCheckDisabled = true;',
			wp_scripts()->get_data( 'stripe', 'before' )
		);
	}

	/**
	 * @dataProvider non_false_filter_value_provider
	 */
	public function test_register_stripe_js_keeps_the_check_on_unless_the_filter_returns_false( $filter_value ) {
		add_filter(
			'wcpay_enforce_stripe_js_origin',
			function () use ( $filter_value ) {
				return $filter_value;
			}
		);

		WC_Payments_Utils::register_stripe_js();

		$this->assertFalse( wp_scripts()->get_data( 'stripe', 'before' ) );
	}

	public function non_false_filter_value_provider(): array {
		return [
			'null'         => [ null ],
			'empty string' => [ '' ],
			'zero'         => [ 0 ],
			'true'         => [ true ],
		];
	}

	/**
	 * @dataProvider woopayments_stripe_js_dependent_provider
	 */
	public function test_stripe_js_loads_async_when_only_woopayments_scripts_depend_on_it( string $handle ) {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ $handle => [ 'stripe' ] ] );

		$html = get_echo( 'wp_print_scripts' );

		$this->assertMatchesRegularExpression( '/\sasync[\s>]/', $this->get_script_tag( $html, 'stripe-js' ) );
		$this->assert_script_tag_is_blocking( $this->get_script_tag( $html, $handle . '-js' ) );
	}

	public function woopayments_stripe_js_dependent_provider(): array {
		return [
			'classic checkout'           => [ 'wcpay-upe-checkout' ],
			'blocks checkout'            => [ 'WCPAY_BLOCKS_CHECKOUT' ],
			'express checkout'           => [ 'WCPAY_EXPRESS_CHECKOUT_ECE' ],
			'BNPL messaging'             => [ 'WCPAY_BNPL_SITE_MESSAGING' ],
			'BNPL messaging, cart block' => [ 'WCPAY_BNPL_CART_BLOCK' ],
		];
	}

	public function test_stripe_js_loads_async_through_the_woocommerce_cart_block() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_BLOCKS_CHECKOUT'  => [ 'stripe' ],
				'wc-cart-block-frontend' => [ 'WCPAY_BLOCKS_CHECKOUT' ],
				'WCPAY_BNPL_CART_BLOCK'  => [ 'wc-cart-block-frontend' ],
			]
		);

		$this->assertMatchesRegularExpression( '/\sasync[\s>]/', $this->get_printed_stripe_js_tag() );
	}

	public function test_stripe_js_loads_async_with_woocommerce_translations_before_the_cart_block() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_BLOCKS_CHECKOUT'  => [ 'stripe' ],
				'wc-cart-block-frontend' => [ 'WCPAY_BLOCKS_CHECKOUT' ],
			]
		);
		wp_add_inline_script( 'wc-cart-block-frontend', 'wp.i18n.setLocaleData( {}, "woocommerce" );', 'before' );

		$this->assertMatchesRegularExpression( '/\sasync[\s>]/', $this->get_printed_stripe_js_tag() );
	}

	public function test_stripe_js_stays_blocking_with_an_inline_script_after_the_cart_block() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_BLOCKS_CHECKOUT'  => [ 'stripe' ],
				'wc-cart-block-frontend' => [ 'WCPAY_BLOCKS_CHECKOUT' ],
			]
		);
		wp_add_inline_script( 'wc-cart-block-frontend', 'window.customStripe = Stripe( "pk_test" );', 'after' );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_when_the_cart_block_depends_on_it_directly() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ 'wc-cart-block-frontend' => [ 'stripe' ] ] );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_on_the_woocommerce_checkout_block() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_BLOCKS_CHECKOUT'      => [ 'stripe' ],
				'wc-checkout-block-frontend' => [ 'WCPAY_BLOCKS_CHECKOUT' ],
			]
		);

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_ignores_dependents_that_are_not_enqueued() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );
		wp_register_script( 'another-stripe-integration', 'https://example.org/other.js', [ 'stripe' ], '1.0', true );

		$this->assertMatchesRegularExpression( '/\sasync[\s>]/', $this->get_printed_stripe_js_tag() );
	}

	public function test_stripe_js_stays_blocking_when_another_plugin_enqueues_it_by_name() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [] );
		wp_enqueue_script( 'stripe' );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_when_another_plugin_enqueues_it_by_name_next_to_ours() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );
		wp_enqueue_script( 'stripe' );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_when_printed_with_nothing_depending_on_it() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [] );

		$this->assert_script_tag_is_blocking( $this->get_script_tag( get_echo( 'wp_print_scripts', [ [ 'stripe' ] ] ), 'stripe-js' ) );
	}

	public function test_stripe_js_keeps_the_loading_strategy_another_plugin_registered_it_with() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [] );
		wp_deregister_script( 'stripe' );
		wp_register_script( 'stripe', 'https://js.stripe.com/v3/', [], null, [ 'strategy' => 'defer' ] ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- As the other plugin registers it.
		wp_register_script( 'WCPAY_EXPRESS_CHECKOUT_ECE', 'https://example.org/ece.js', [ 'stripe' ], '1.0', true );
		wp_enqueue_script( 'WCPAY_EXPRESS_CHECKOUT_ECE' );

		// WordPress prints it blocking, because our bundle is blocking, and marks the strategy it set aside.
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Expected markup.
		$this->assertSame( '<script data-wp-strategy="defer" id="stripe-js" src="https://js.stripe.com/v3/">', $this->get_printed_stripe_js_tag() );
	}

	/**
	 * @dataProvider loading_attribute_provider
	 */
	public function test_stripe_js_keeps_a_loading_attribute_another_filter_set( string $attribute, $value, string $expected_tag ) {
		$this->skip_unless_wordpress_filters_script_tags();

		add_filter(
			'wp_script_attributes',
			function ( $attributes ) use ( $attribute, $value ) {
				if ( 'stripe-js' === ( $attributes['id'] ?? null ) ) {
					$attributes[ $attribute ] = $value;
				}
				return $attributes;
			},
			5
		);
		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );

		$this->assertSame( $expected_tag, $this->get_printed_stripe_js_tag() );
	}

	public function loading_attribute_provider(): array {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Expected markup.
		return [
			'defer' => [ 'defer', true, '<script defer id="stripe-js" src="https://js.stripe.com/v3/?ver=3.0">' ],
			'async' => [ 'async', 'async', '<script async="async" id="stripe-js" src="https://js.stripe.com/v3/?ver=3.0">' ],
		];
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	public function test_stripe_js_stays_blocking_when_another_plugin_script_depends_on_it() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ],
				'another-stripe-integration' => [ 'stripe' ],
			]
		);

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_when_another_script_depends_on_a_woopayments_script() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents(
			[
				'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ],
				'custom-express-buttons'     => [ 'WCPAY_EXPRESS_CHECKOUT_ECE' ],
			]
		);

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function test_stripe_js_stays_blocking_with_an_inline_script_after_it() {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );
		wp_add_inline_script( 'stripe', 'window.customStripe = Stripe( "pk_test" );', 'after' );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	/**
	 * @dataProvider inline_script_position_provider
	 */
	public function test_stripe_js_stays_blocking_with_an_inline_script_on_a_woopayments_dependent( string $position ) {
		$this->skip_unless_wordpress_filters_script_tags();

		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );
		wp_add_inline_script( 'WCPAY_EXPRESS_CHECKOUT_ECE', 'window.customStripe = Stripe( "pk_test" );', $position );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function inline_script_position_provider(): array {
		return [
			'before' => [ 'before' ],
			'after'  => [ 'after' ],
		];
	}

	/**
	 * @dataProvider filter_value_other_than_true_provider
	 */
	public function test_stripe_js_stays_blocking_unless_the_filter_returns_true( $filter_value ) {
		$this->skip_unless_wordpress_filters_script_tags();

		add_filter(
			'wcpay_stripe_js_async',
			function () use ( $filter_value ) {
				return $filter_value;
			}
		);
		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );

		$this->assert_printed_stripe_js_tag_is_blocking();
	}

	public function filter_value_other_than_true_provider(): array {
		return [
			'false'  => [ false ],
			'one'    => [ 1 ],
			'string' => [ 'yes' ],
			'null'   => [ null ],
		];
	}

	public function test_stripe_js_stays_blocking_where_wordpress_does_not_filter_script_tags() {
		if ( $this->wordpress_filters_script_tags() ) {
			$this->markTestSkipped( 'Covers WordPress 6.0 to 6.3, which print enqueued script tags without wp_script_attributes.' );
		}

		$this->register_stripe_js_with_dependents( [ 'WCPAY_EXPRESS_CHECKOUT_ECE' => [ 'stripe' ] ] );

		// The page qualifies for `async`, so only WordPress not passing the tag to the filter keeps it blocking.
		$this->assertTrue( WC_Payments_Utils::maybe_load_stripe_js_async( [ 'id' => 'stripe-js' ] )['async'] );

		// Printed without the `wp_print_scripts` action: below WordPress 6.5 it reaches Jetpack Assets'
		// Script_Data, which calls wp_is_serving_rest_request(), a WordPress 6.5 function.
		$this->assert_script_tag_is_blocking( $this->get_script_tag( get_echo( [ wp_scripts(), 'do_items' ] ), 'stripe-js' ) );
	}

	/**
	 * Whether WordPress passes enqueued script tags through `wp_script_attributes`, which it does from 6.4.
	 *
	 * WC_Payments_Utils::maybe_load_stripe_js_async() only sees the Stripe.js tag there; below 6.4 the tag
	 * prints as WordPress builds it.
	 *
	 * @return bool
	 */
	private function wordpress_filters_script_tags(): bool {
		return version_compare( get_bloginfo( 'version' ), '6.4', '>=' );
	}

	private function skip_unless_wordpress_filters_script_tags() {
		if ( ! $this->wordpress_filters_script_tags() ) {
			$this->markTestSkipped( 'WordPress passes enqueued script tags through wp_script_attributes from 6.4.' );
		}
	}

	/**
	 * Registers Stripe.js on an empty script registry, then registers and enqueues the given scripts.
	 *
	 * @param array $dependents Script handle => its dependencies, in registration order.
	 */
	private function register_stripe_js_with_dependents( array $dependents ) {
		$this->original_wp_scripts = $GLOBALS['wp_scripts'] ?? null;
		$this->replaced_wp_scripts = true;
		$GLOBALS['wp_scripts']     = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate dependency resolution.

		WC_Payments_Utils::register_stripe_js();
		foreach ( $dependents as $handle => $deps ) {
			wp_register_script( $handle, 'https://example.org/' . $handle . '.js', $deps, '1.0', true );
			wp_enqueue_script( $handle );
		}
	}

	private function get_printed_stripe_js_tag(): string {
		return $this->get_script_tag( get_echo( 'wp_print_scripts' ), 'stripe-js' );
	}

	private function get_script_tag( string $html, string $id ): string {
		// WordPress quotes attributes with " from 6.4 and with ' before it.
		$this->assertSame( 1, preg_match( '/<script[^>]*\bid=(["\'])' . preg_quote( $id, '/' ) . '\1[^>]*>/', $html, $matches ) );

		return $matches[0];
	}

	private function assert_printed_stripe_js_tag_is_blocking() {
		$this->assert_script_tag_is_blocking( $this->get_printed_stripe_js_tag() );
	}

	private function assert_script_tag_is_blocking( string $tag ) {
		$this->assertDoesNotMatchRegularExpression( '/\s(async|defer)[\s>=]/', $tag );
	}
}
