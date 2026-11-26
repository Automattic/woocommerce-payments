<?php
/**
 * Class SubscriptionProductGuardServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Order;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Factory;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_REST_Exception;
use WCPay\Constants\Order_Status;
use WCPay\Internal\Product\SubscriptionProductPlaceholder;
use WCPay\Internal\Product\VariableSubscriptionProductPlaceholder;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\SubscriptionProductGuardService;
use WCPAY_UnitTestCase;
use WP_Error;
use WP_REST_Request;

/**
 * SubscriptionProductGuardService unit tests.
 *
 * The suite defines `WC_Product_Subscription` and `WC_Product_Variable_Subscription` test doubles, standing in for
 * WooCommerce Subscriptions, and `wcs_get_subscriptions()` for its API. While the simulated extension is inactive,
 * the product class filter hides the classes from WooCommerce and the legacy proxy, whose `call_function()` alone is
 * mocked, hides classes and API from the guard. A stopped extension keeps its classes loadable but has no API. The
 * REST controllers' explicit type path checks for the classes without that filter and still sees the doubles, so it is
 * tested through the guard's callbacks.
 */
class SubscriptionProductGuardServiceTest extends WCPAY_UnitTestCase {
	const ENGINE_CLASSES = [ 'WC_Product_Subscription', 'WC_Product_Variable_Subscription' ];
	const VARIATION_SKU  = 'variation-sku';

	/**
	 * @var LegacyProxy|MockObject
	 */
	private $mock_legacy_proxy;

	/**
	 * @var SubscriptionProductGuardService
	 */
	private $guard;

	/**
	 * Whether the simulated subscriptions extension provides its product classes.
	 *
	 * @var bool
	 */
	private $extension_active = false;

	/**
	 * Whether the simulated extension's product classes can be loaded although its API does not run, as when
	 * WooCommerce Subscriptions stops itself after registering its autoloader.
	 *
	 * @var bool
	 */
	private $classes_loadable = false;

	public function set_up() {
		parent::set_up();

		$this->mock_legacy_proxy = $this->getMockBuilder( LegacyProxy::class )->onlyMethods( [ 'call_function' ] )->getMock();
		$this->mock_legacy_proxy->method( 'call_function' )->willReturnCallback(
			function ( string $name, ...$params ) {
				if ( 'class_exists' === $name && in_array( $params[0], self::ENGINE_CLASSES, true ) ) {
					return $this->extension_active || $this->classes_loadable;
				}
				if ( 'function_exists' === $name && 'wcs_get_subscriptions' === $params[0] ) {
					return $this->extension_active;
				}
				return $name( ...$params );
			}
		);

		$this->guard = new SubscriptionProductGuardService( $this->mock_legacy_proxy );
		$this->guard->init_hooks();
		// WooCommerce checks the class it derived itself, so hide the doubles from it too, just before the guard runs.
		add_filter( 'woocommerce_product_class', [ $this, 'hide_extension_classes' ], 19 );
	}

	/**
	 * Swaps the test doubles for a class that does not exist while the simulated extension is inactive.
	 *
	 * @param mixed $classname Product class name.
	 *
	 * @return mixed
	 */
	public function hide_extension_classes( $classname ) {
		$hidden = ! $this->extension_active && ! $this->classes_loadable;

		return $hidden && in_array( $classname, self::ENGINE_CLASSES, true ) ? 'WCPay_Test_Missing_' . $classname : $classname;
	}

	public function tear_down() {
		// WordPress's test case removes the hooks the test added.
		unset( $GLOBALS['post'] );
		$_POST = [];
		parent::tear_down();
	}

	/**
	 * @return array
	 */
	public function provide_subscription_types(): array {
		return [
			'simple subscription'   => [ 'subscription', SubscriptionProductPlaceholder::class ],
			'variable subscription' => [ 'variable-subscription', VariableSubscriptionProductPlaceholder::class ],
		];
	}

	public function test_subscription_products_and_their_variations_cannot_be_bought() {
		$simple_id    = $this->create_subscription_product( 'subscription' );
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );
		WC()->cart->empty_cart();

		$variation             = wc_get_product( $variation_id );
		$simple_added          = WC()->cart->add_to_cart( $simple_id );
		$variation_added       = WC()->cart->add_to_cart( $variable_id, 1, $variation_id, [ 'attribute_size' => 'S' ] );
		$cart_empty_afterwards = WC()->cart->is_empty();
		wc_clear_notices();

		$this->assertFalse( wc_get_product( $simple_id )->is_purchasable() );
		$this->assertFalse( wc_get_product( $variable_id )->is_purchasable() );
		// A variation loaded by its own ID is an ordinary variation; its parent decides.
		$this->assertInstanceOf( WC_Product_Variation::class, $variation );
		$this->assertFalse( $variation->is_purchasable() );
		$this->assertFalse( $simple_added );
		$this->assertFalse( $variation_added );
		$this->assertTrue( $cart_empty_afterwards );
	}

	public function test_other_products_stay_purchasable() {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->save();
		$variation_id = $this->create_variation( $this->create_other_variable_product() );

		$this->assertTrue( wc_get_product( $product->get_id() )->is_purchasable() );
		$this->assertTrue( wc_get_product( $variation_id )->is_purchasable() );
	}

	public function test_hook_callbacks_leave_values_they_do_not_handle_alone() {
		$request = new WP_REST_Request( 'POST' );
		$error   = new WP_Error( 'earlier_error' );
		$batch   = new WP_REST_Request( 'POST' );
		$batch->set_param( 'create', [ 'not an item' ] );
		$batch_handler     = [ 'callback' => [ new \WC_REST_Products_Controller(), 'batch_items' ] ];
		$variation_handler = [ 'callback' => [ new \WC_REST_Product_Variations_Controller(), 'update_item' ] ];

		$this->assertSame( 'not an array', $this->guard->keep_stored_type_selectable( 'not an array' ) );
		$this->assertFalse( $this->guard->filter_admin_product_search( false ) );
		$this->assertSame( $error, $this->guard->screen_rest_request( $error, $request, '/wc/v3/products', [] ) );
		$this->assertNull( $this->guard->screen_rest_request( null, $request, '/wc/v3/products', [] ) );
		$this->assertNull( $this->guard->screen_rest_request( null, $request, '/wc/v3/products/1/variations/2', $variation_handler ) );
		$this->assertNull( $this->guard->screen_rest_request( null, $batch, '/wc/v3/products/batch', $batch_handler ) );
		$this->assertSame( [ 'not an item' ], $batch->get_param( 'create' ) );
		$this->assertNull( $this->guard->check_rest_v1_product( null, $request ) );
		$this->assertNull( $this->guard->check_rest_v1_order_items( null, $request ) );
	}

	public function test_a_single_rest_update_naming_the_stored_type_saves_through_the_placeholder() {
		$product_id = $this->create_subscription_product( 'subscription' );
		$request    = new WP_REST_Request( 'PUT' );
		$request->set_param( 'id', $product_id );
		$request->set_param( 'type', 'subscription' );
		$handler = [ 'callback' => [ new \WC_REST_Products_Controller(), 'update_item' ] ];

		$result = $this->guard->screen_rest_request( null, $request, '/wc/v3/products/(?P<id>[\d]+)', $handler );

		$this->assertNull( $result );
		$this->assertFalse( $request->has_param( 'type' ) );
	}

	/**
	 * @return array
	 */
	public function provide_admin_order_items(): array {
		return [
			'simple subscription'                => [ 'subscription', false ],
			'variable subscription'              => [ 'variable-subscription', false ],
			'variation of a variable, by its ID' => [ 'variable-subscription', true ],
		];
	}

	/**
	 * @dataProvider provide_admin_order_items
	 */
	public function test_admin_cannot_add_subscription_products_to_orders( string $type, bool $add_variation ) {
		$product_id = $this->create_subscription_product( $type );
		if ( $add_variation ) {
			$product_id = $this->create_variation( $product_id );
		}

		$result = $this->validate_admin_order_item( wc_get_product( $product_id ) );

		$this->assertSame( 'wcpay_subscription_product_unavailable', $result->get_error_code() );
	}

	public function test_admin_can_add_other_products_to_orders() {
		$product = new WC_Product_Simple();
		$product->save();

		$result = $this->validate_admin_order_item( $product );

		$this->assertFalse( $result->has_errors() );
	}

	/**
	 * @dataProvider provide_subscription_types
	 */
	public function test_the_product_editor_keeps_offering_and_saving_the_stored_type( string $type ) {
		$product_id      = $this->create_subscription_product( $type );
		$GLOBALS['post'] = get_post( $product_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The product editor sets it.
		require_once WC()->plugin_path() . '/includes/admin/meta-boxes/class-wc-meta-box-product-data.php';

		$offered_types = wc_get_product_types();
		// The form posts the type selected in the type selector, which keeps the stored type.
		$_POST = [ 'product-type' => $type ];
		\WC_Meta_Box_Product_Data::save( $product_id, get_post( $product_id ) );
		$this->forget_product( $product_id );

		$this->assertArrayHasKey( $type, $offered_types );
		$this->assertSame( $type, WC_Product_Factory::get_product_type( $product_id ) );
	}

	public function test_the_product_editor_offers_no_subscription_type_for_other_products() {
		$product = new WC_Product_Simple();
		$product->save();
		$GLOBALS['post'] = get_post( $product->get_id() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The product editor sets it.

		$types = wc_get_product_types();

		$this->assertArrayNotHasKey( 'subscription', $types );
		$this->assertArrayNotHasKey( 'variable-subscription', $types );
	}

	/**
	 * @return array
	 */
	public function provide_rest_controllers(): array {
		return [
			'v1' => [ 'WC_REST_Products_V1_Controller' ],
			'v2' => [ 'WC_REST_Products_V2_Controller' ],
			'v3' => [ 'WC_REST_Products_Controller' ],
		];
	}

	/**
	 * @dataProvider provide_rest_controllers
	 */
	public function test_rest_updates_that_do_not_name_a_type_keep_the_stored_type( string $controller_class ) {
		foreach ( [ 'subscription', 'variable-subscription' ] as $type ) {
			$product_id = $this->create_subscription_product( $type );
			$request    = new WP_REST_Request( 'PUT' );
			$request->set_param( 'id', $product_id );
			$request->set_param( 'name', 'Renamed through REST' );

			$response = ( new $controller_class() )->update_item( $request );
			$this->forget_product( $product_id );

			$this->assertNotWPError( $response );
			$this->assertSame( $type, WC_Product_Factory::get_product_type( $product_id ) );
			$this->assertSame( $type, $response->get_data()['type'] );
			$this->assertSame( 'Renamed through REST', get_the_title( $product_id ) );
		}
	}

	public function test_rest_v1_rejects_a_named_subscription_type_it_would_store_as_simple() {
		$product_id = $this->create_subscription_product( 'subscription' );
		$request    = new WP_REST_Request( 'PUT' );
		$request->set_param( 'id', $product_id );
		$request->set_param( 'type', 'subscription' );

		$this->expectException( WC_REST_Exception::class );
		$this->expectExceptionCode( 400 );

		// Version 1 builds a simple product when the type's class does not exist.
		$this->guard->check_rest_v1_product( new WC_Product_Simple( $product_id ), $request );
	}

	public function test_rest_v2_and_v3_reject_a_named_subscription_type_they_would_store_as_simple() {
		$request = new WP_REST_Request( 'POST' );
		$request->set_param( 'type', 'variable-subscription' );

		$result = $this->guard->check_rest_product( new WC_Product_Simple(), $request );

		$this->assertSame( 'wcpay_subscription_product_unavailable', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
	}

	/**
	 * @dataProvider provide_subscription_types
	 */
	public function test_rest_requests_that_keep_the_named_type_pass( string $type, string $placeholder ) {
		$request = new WP_REST_Request( 'PUT' );
		$request->set_param( 'type', $type );
		$product = new $placeholder();

		$this->assertSame( $product, $this->guard->check_rest_v1_product( $product, $request ) );
		$this->assertSame( $product, $this->guard->check_rest_product( $product, $request ) );
	}

	public function test_rest_requests_for_other_types_pass() {
		$request = new WP_REST_Request( 'PUT' );
		$request->set_param( 'type', 'simple' );
		$product = new WC_Product_Simple();

		$this->assertSame( $product, $this->guard->check_rest_v1_product( $product, $request ) );
		$this->assertSame( $product, $this->guard->check_rest_product( $product, $request ) );
	}

	public function test_woocommerce_subscriptions_finds_the_products_intact_when_it_returns() {
		$simple_id    = $this->create_subscription_product( 'subscription' );
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );
		foreach ( [ $simple_id, $variable_id ] as $product_id ) {
			$product = wc_get_product( $product_id );
			$product->set_name( 'Saved while no extension was active' );
			$product->save();
			$this->forget_product( $product_id );
		}
		$placeholder = wc_get_product( $variable_id );

		$this->extension_active = true;
		$simple                 = wc_get_product( $simple_id );
		$variable               = wc_get_product( $variable_id );

		$this->assertInstanceOf( VariableSubscriptionProductPlaceholder::class, $placeholder );
		$this->assertSame( [ 'size' ], array_keys( $placeholder->get_attributes() ) );
		$this->assertSame( [ $variation_id ], $placeholder->get_children() );
		$this->assertInstanceOf( 'WC_Product_Subscription', $simple );
		$this->assertSame( 'Saved while no extension was active', $simple->get_name() );
		$this->assertSame( 'Saved while no extension was active', $variable->get_name() );
		$this->assertInstanceOf( 'WC_Product_Variable_Subscription', $variable );
		$this->assertSame( [ 'size' ], array_keys( $variable->get_attributes() ) );
		$this->assertSame( [ $variation_id ], $variable->get_children() );
		$this->assertFalse( $this->validate_admin_order_item( wc_get_product( $variation_id ) )->has_errors() );
		$this->assertFalse( $this->validate_admin_order_item( $simple )->has_errors() );
	}

	public function test_keeps_a_data_store_an_extension_registered() {
		$this->assertSame( [ 'product-variable-subscription' => 'Extension_Store' ], $this->guard->add_data_stores( [ 'product-variable-subscription' => 'Extension_Store' ] ) );
		$this->assertSame( [ 'product-variable-subscription' => 'WC_Product_Variable_Data_Store_CPT' ], $this->guard->add_data_stores( [] ) );
	}

	/**
	 * @dataProvider provide_subscription_types
	 */
	public function test_a_stopped_woocommerce_subscriptions_does_not_supply_its_classes( string $type, string $placeholder ) {
		$product_id             = $this->create_subscription_product( $type );
		$this->classes_loadable = true;

		$product = wc_get_product( $product_id );

		$this->assertInstanceOf( $placeholder, $product );
		$this->assertFalse( $product->is_purchasable() );
	}

	public function test_a_variation_stays_unpurchasable_while_woocommerce_subscriptions_is_stopped() {
		$variable_id            = $this->create_subscription_product( 'variable-subscription' );
		$variation_id           = $this->create_variation( $variable_id );
		$this->classes_loadable = true;

		$this->assertFalse( wc_get_product( $variation_id )->is_purchasable() );
		$this->assertTrue( $this->validate_admin_order_item( wc_get_product( $variation_id ) )->has_errors() );
	}

	public function test_keeps_a_class_another_extension_provides_for_the_type() {
		$product_id = $this->create_subscription_product( 'subscription' );
		add_filter(
			'woocommerce_product_class',
			function ( $classname, $product_type ) {
				return 'subscription' === $product_type ? WC_Product_Simple::class : $classname;
			},
			15,
			2
		);

		$this->assertSame( 'WC_Product_Simple', get_class( wc_get_product( $product_id ) ) );
	}

	/**
	 * @dataProvider provide_rest_controllers
	 */
	public function test_rest_rejects_an_explicit_type_while_woocommerce_subscriptions_is_stopped( string $controller_class ) {
		$this->classes_loadable = true;
		$request                = new WP_REST_Request( 'POST' );
		$request->set_param( 'name', 'New subscription' );
		$request->set_param( 'type', 'subscription' );

		$response = ( new $controller_class() )->create_item( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'wcpay_subscription_product_unavailable', $response->get_error_code() );
	}

	public function test_a_product_batch_rejects_only_the_item_naming_an_unloadable_type() {
		$this->act_as_administrator();
		$attachments_before = $this->count_posts( 'attachment' );
		$request            = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			[
				'create' => [
					[ 'name' => 'Ordinary product' ],
					[
						'name'   => 'Subscription product',
						'type'   => 'subscription',
						'images' => [ [ 'src' => 'https://example.test/subscription.png' ] ],
					],
					[ 'name' => 'Another ordinary product' ],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertCount( 3, $data['create'] );
		$this->assertSame( 'Ordinary product', $data['create'][0]['name'] );
		$this->assertSame( 0, $data['create'][1]['id'] );
		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['create'][1]['error']['code'] );
		$this->assertSame( 'Another ordinary product', $data['create'][2]['name'] );
		$this->assertSame( $attachments_before, $this->count_posts( 'attachment' ) );
	}

	public function test_an_oversized_product_batch_is_refused_whole_as_before() {
		$this->act_as_administrator();
		$products_before = $this->count_posts( 'product' );
		add_filter(
			'woocommerce_rest_batch_items_limit',
			function () {
				return 2;
			}
		);
		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			[
				'create' => [
					[ 'name' => 'Ordinary product' ],
					[
						'name' => 'Subscription product',
						'type' => 'subscription',
					],
					[ 'name' => 'Another ordinary product' ],
				],
			]
		);

		$response = rest_do_request( $request );

		$this->assertSame( 413, $response->get_status() );
		$this->assertSame( $products_before, $this->count_posts( 'product' ) );
	}

	public function test_a_batch_item_the_user_may_not_edit_gets_the_permission_error() {
		if ( version_compare( WC_VERSION, '9.6.0', '<' ) ) {
			$this->markTestSkipped( 'Batch requests check each item\'s permissions from WooCommerce 9.6.' );
		}
		$this->act_as_administrator();
		$product_id = $this->create_subscription_product( 'subscription' );
		add_filter(
			'woocommerce_rest_check_permissions',
			function ( $permission, $context, $object_id ) use ( $product_id ) {
				return 'edit' === $context && $product_id === (int) $object_id ? false : $permission;
			},
			10,
			3
		);
		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			[
				'update' => [
					[
						'id'   => $product_id,
						'type' => 'variable-subscription',
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 'woocommerce_rest_cannot_edit', $data['update'][0]['error']['code'] );
	}

	public function test_a_later_batch_update_of_the_same_product_naming_its_subscription_type_is_rejected() {
		$this->act_as_administrator();
		$product_id = $this->create_subscription_product( 'subscription' );
		$request    = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			[
				'update' => [
					[
						'id'   => $product_id,
						'type' => 'simple',
					],
					[
						'id'   => $product_id,
						'type' => 'subscription',
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();
		$this->forget_product( $product_id );

		$this->assertArrayNotHasKey( 'error', $data['update'][0] );
		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['update'][1]['error']['code'] );
		$this->assertSame( $product_id, $data['update'][1]['id'] );
		$this->assertSame( 'simple', WC_Product_Factory::get_product_type( $product_id ) );
	}

	public function test_an_order_batch_cannot_move_a_line_by_a_numeric_sku() {
		$this->act_as_administrator();
		$subscription = wc_get_product( $this->create_subscription_product( 'subscription' ) );
		$subscription->set_sku( '424242' );
		$subscription->save();
		[ $order, $item_id, $product_id ] = $this->create_processing_order_with_a_stock_managed_line();
		$stock_before                     = wc_get_product( $product_id )->get_stock_quantity();
		// Single routes refuse a numeric SKU in argument validation; batches skip that validation.
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
		$request->set_body_params(
			[
				'update' => [
					[
						'id'         => $order->get_id(),
						'line_items' => [
							[
								'id'       => $item_id,
								'sku'      => 424242,
								'quantity' => 1,
							],
						],
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['update'][0]['error']['code'] );
		$this->assertSame( $product_id, wc_get_order( $order->get_id() )->get_item( $item_id )->get_product_id() );
		$this->assertSame( $stock_before, wc_get_product( $product_id )->get_stock_quantity() );
	}

	public function test_a_rejected_batch_create_ignores_images_from_the_query() {
		$this->act_as_administrator();
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Original alt text' );
		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		// WooCommerce copies the batch's query parameters into every created item.
		$request->set_query_params(
			[
				'images' => [
					[
						'id'  => $attachment_id,
						'alt' => 'Changed alt text',
					],
				],
			]
		);
		$request->set_body_params(
			[
				'create' => [
					[
						'name' => 'Subscription product',
						'type' => 'subscription',
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['create'][0]['error']['code'] );
		$this->assertSame( 'Original alt text', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	public function test_an_order_batch_treats_only_an_integer_zero_quantity_as_a_removal() {
		$this->act_as_administrator();
		$subscription_id = $this->create_subscription_product( 'subscription' );
		$order           = WC_Helper_Order::create_order();
		$item_id         = array_key_first( $order->get_items() );
		$request         = new WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
		$request->set_body_params(
			[
				'update' => [
					[
						'id'         => $order->get_id(),
						'line_items' => [
							[
								'id'         => $item_id,
								'product_id' => $subscription_id,
								'quantity'   => '0',
							],
						],
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['update'][0]['error']['code'] );
	}

	/**
	 * @return array
	 */
	public function provide_variation_line_updates(): array {
		return [
			'naming the parent keeps the variation' => [ [ 'quantity' => 2 ], 200, null ],
			// The variation's own SKU resolves to the variation; the explicit 0 still moves the line.
			'an explicit variation ID of 0 would move the line to the parent' => [
				[
					'sku'          => self::VARIATION_SKU,
					'variation_id' => 0,
				],
				400,
				'wcpay_subscription_product_unavailable',
			],
		];
	}

	/**
	 * A REST order update that names the variable parent of an existing variation line keeps the line on the variation.
	 *
	 * @dataProvider provide_variation_line_updates
	 */
	public function test_a_rest_order_update_naming_the_parent_of_a_variation_line_keeps_the_variation( array $line_changes, int $expected_status, ?string $expected_code ) {
		if ( version_compare( WC_VERSION, '11.1.0', '<' ) ) {
			$this->markTestSkipped( 'WooCommerce keeps the variation on such updates from 11.1.' );
		}
		$this->act_as_administrator();
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );
		$variation    = wc_get_product( $variation_id );
		$variation->set_sku( self::VARIATION_SKU );
		$variation->save();
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $variation );
		$item->set_quantity( 1 );
		$order->add_item( $item );
		$order->save();
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			[
				'line_items' => [
					array_merge(
						[
							'id'         => $item->get_id(),
							'product_id' => $variable_id,
						],
						$line_changes
					),
				],
			]
		);

		$response = rest_do_request( $request );

		$this->assertSame( $expected_status, $response->get_status() );
		$this->assertSame( $expected_code, $response->get_data()['code'] ?? null );
		$this->assertSame( $variation_id, wc_get_order( $order->get_id() )->get_item( $item->get_id() )->get_variation_id() );
	}

	public function test_rest_screening_runs_after_the_route_permission_check() {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params( [ 'create' => [ [ 'type' => 'subscription' ] ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 401, $response->get_status() );
		$this->assertNotSame( 'wcpay_subscription_product_unavailable', $response->get_data()['code'] );
	}

	/**
	 * @return array
	 */
	public function provide_batch_route_spellings(): array {
		return [
			'canonical'         => [ '/wc/v3/products/batch' ],
			'other capitalized' => [ '/WC/V3/Products/Batch' ],
		];
	}

	/**
	 * The screening follows the matched controller, so the spelling of the route does not matter.
	 *
	 * @dataProvider provide_batch_route_spellings
	 */
	public function test_a_rest_update_naming_the_stored_type_of_a_stopped_extension_saves_through_the_placeholder( string $route ) {
		$this->act_as_administrator();
		$product_id    = $this->create_subscription_product( 'subscription' );
		$attachment_id = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$product       = wc_get_product( $product_id );
		$product->set_image_id( $attachment_id );
		$product->save();
		$this->classes_loadable = true;
		// Single routes refuse an unregistered type before any callback; batches skip that validation.
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_body_params(
			[
				'update' => [
					[
						'id'     => $product_id,
						'type'   => 'subscription',
						'images' => [
							[
								'id'  => $attachment_id,
								'alt' => 'Updated alt text',
							],
						],
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();
		$this->forget_product( $product_id );

		$this->assertArrayNotHasKey( 'error', $data['update'][0], wp_json_encode( $data['update'][0]['error'] ?? null ) );
		$this->assertSame( 'subscription', $data['update'][0]['type'] );
		$this->assertSame( 'subscription', WC_Product_Factory::get_product_type( $product_id ) );
		$this->assertSame( 'Updated alt text', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
	}

	public function test_a_rest_order_update_cannot_move_an_existing_line_to_a_subscription_product() {
		$this->act_as_administrator();
		$subscription_id                  = $this->create_subscription_product( 'subscription' );
		[ $order, $item_id, $product_id ] = $this->create_processing_order_with_a_stock_managed_line();
		$stock_before                     = wc_get_product( $product_id )->get_stock_quantity();
		$request                          = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params(
			[
				'line_items' => [
					[
						'id'         => $item_id,
						'product_id' => $subscription_id,
						'quantity'   => 1,
					],
				],
			]
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpay_subscription_product_unavailable', $response->get_data()['code'] );
		$this->assertSame( $product_id, wc_get_order( $order->get_id() )->get_item( $item_id )->get_product_id() );
		$this->assertSame( $stock_before, wc_get_product( $product_id )->get_stock_quantity() );
	}

	/**
	 * @return array
	 */
	public function provide_updates_of_a_subscription_line(): array {
		return [
			'naming its product, with a new quantity' => [ true, 2, 2 ],
			'changing only its quantity'              => [ false, 3, 3 ],
			'removing it'                             => [ true, 0, null ],
		];
	}

	/**
	 * @dataProvider provide_updates_of_a_subscription_line
	 */
	public function test_a_rest_order_update_can_change_or_remove_a_subscription_line_already_on_the_order( bool $names_product, int $quantity, ?int $expected_quantity ) {
		$this->act_as_administrator();
		$subscription_id = $this->create_subscription_product( 'subscription' );
		$order           = WC_Helper_Order::create_order( 1, 50, wc_get_product( $subscription_id ) );
		$item_id         = array_key_first( $order->get_items() );
		$line            = [
			'id'       => $item_id,
			'quantity' => $quantity,
		];
		if ( $names_product ) {
			$line['product_id'] = $subscription_id;
		}
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_body_params( [ 'line_items' => [ $line ] ] );

		$response = rest_do_request( $request );

		$item = wc_get_order( $order->get_id() )->get_item( $item_id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected_quantity, $item ? $item->get_quantity() : null );
	}

	public function test_an_order_batch_rejects_only_the_order_adding_a_subscription_product() {
		$this->act_as_administrator();
		$subscription_id = $this->create_subscription_product( 'subscription' );
		$product         = new WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->save();
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders/batch' );
		$request->set_body_params(
			[
				'create' => [
					[
						'line_items' => [
							[
								'product_id' => $subscription_id,
								'quantity'   => 1,
							],
						],
					],
					[
						'line_items' => [
							[
								'product_id' => $product->get_id(),
								'quantity'   => 1,
							],
						],
					],
				],
			]
		);

		$data = rest_do_request( $request )->get_data();

		$this->assertSame( 'wcpay_subscription_product_unavailable', $data['create'][0]['error']['code'] );
		$this->assertGreaterThan( 0, $data['create'][1]['id'] );
	}

	/**
	 * @dataProvider provide_rest_controllers
	 */
	public function test_rest_force_delete_removes_the_variations_too( string $controller_class ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );
		$request      = new WP_REST_Request( 'DELETE' );
		$request->set_param( 'id', $variable_id );
		$request->set_param( 'force', true );

		$response = ( new $controller_class() )->delete_item( $request );

		$this->assertNotWPError( $response );
		$this->assertNull( get_post( $variable_id ) );
		$this->assertNull( get_post( $variation_id ) );
	}

	/**
	 * @return array
	 */
	public function provide_order_controllers(): array {
		return [
			'v1' => [ 'WC_REST_Orders_V1_Controller' ],
			'v2' => [ 'WC_REST_Orders_V2_Controller' ],
			'v3' => [ 'WC_REST_Orders_Controller' ],
		];
	}

	/**
	 * @dataProvider provide_order_controllers
	 */
	public function test_rest_orders_cannot_add_subscription_products_or_their_variations( string $controller_class ) {
		$simple_id    = $this->create_subscription_product( 'subscription' );
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );

		foreach ( [
			[ 'product_id' => $simple_id ],
			[
				'product_id'   => $variable_id,
				'variation_id' => $variation_id,
			],
		] as $line_item ) {
			$request = new WP_REST_Request( 'POST' );
			$request->set_param( 'line_items', [ array_merge( $line_item, [ 'quantity' => 1 ] ) ] );

			$response = ( new $controller_class() )->create_item( $request );

			$this->assertWPError( $response );
			$this->assertSame( 'wcpay_subscription_product_unavailable', $response->get_error_code() );
		}
	}

	public function test_rest_orders_can_still_add_other_products() {
		$this->act_as_administrator();
		$product = new WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->save();
		$variable_id  = $this->create_other_variable_product();
		$variation_id = $this->create_variation( $variable_id );
		$request      = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_body_params(
			[
				'line_items' => [
					[
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					],
					[
						'product_id'   => $variable_id,
						'variation_id' => $variation_id,
						'quantity'     => 1,
					],
				],
			]
		);

		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assertCount( 2, wc_get_order( $response->get_data()['id'] )->get_items() );
	}

	public function test_admin_product_search_leaves_out_subscription_products_and_their_variations() {
		$simple_id    = $this->create_subscription_product( 'subscription' );
		$variable_id  = $this->create_subscription_product( 'variable-subscription' );
		$variation_id = $this->create_variation( $variable_id );
		$other        = new WC_Product_Simple();
		$other->save();

		$found = $this->guard->filter_admin_product_search(
			[
				$simple_id       => 'Simple subscription',
				$variable_id     => 'Variable subscription',
				$variation_id    => 'Variation',
				$other->get_id() => 'Other',
			]
		);

		$this->assertSame( [ $other->get_id() ], array_keys( $found ) );
	}

	/**
	 * Logs in an administrator, who may use the products and orders REST routes.
	 */
	private function act_as_administrator() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Counts posts of a type, in any status.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return int
	 */
	private function count_posts( string $post_type ): int {
		return array_sum( (array) wp_count_posts( $post_type ) );
	}

	/**
	 * Creates a processing order with one line for a stock-managed simple product.
	 *
	 * On a processing order WooCommerce adjusts stock, and saves the line, before the insert checks run.
	 *
	 * @return array The order, its line's item ID and the product ID.
	 */
	private function create_processing_order_with_a_stock_managed_line(): array {
		$product = new WC_Product_Simple();
		$product->set_regular_price( '10' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order = WC_Helper_Order::create_order( 1, 50, $product );
		$order->set_status( Order_Status::PROCESSING );
		$order->save();

		return [ $order, array_key_first( $order->get_items() ), $product->get_id() ];
	}

	/**
	 * Runs the validation WooCommerce applies when an admin adds a product to an order.
	 *
	 * @param WC_Product $product The product being added.
	 *
	 * @return WP_Error
	 */
	private function validate_admin_order_item( WC_Product $product ): WP_Error {
		/** This filter is documented in WooCommerce's includes/class-wc-ajax.php */
		return apply_filters( 'woocommerce_ajax_add_order_item_validation', new WP_Error(), $product, WC_Helper_Order::create_order(), 1 );
	}

	/**
	 * Creates a published variable product that is not a subscription.
	 *
	 * @return int
	 */
	private function create_other_variable_product(): int {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'size' );
		$attribute->set_options( [ 'S', 'M' ] );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$product = new WC_Product_Variable();
		$product->set_name( 'Variable product' );
		$product->set_status( 'publish' );
		$product->set_attributes( [ $attribute ] );
		$product->save();

		return $product->get_id();
	}

	/**
	 * Creates a published subscription product the way WooCommerce Subscriptions would store it.
	 *
	 * @param string $type Product type.
	 *
	 * @return int
	 */
	private function create_subscription_product( string $type ): int {
		$this->extension_active = true;
		$product                = wc_get_product_object( $type );
		$product->set_name( 'Subscription product' );
		$product->set_status( 'publish' );
		if ( 'variable-subscription' === $type ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_name( 'size' );
			$attribute->set_options( [ 'S', 'M' ] );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$product->set_attributes( [ $attribute ] );
		} else {
			$product->set_regular_price( '10' );
		}
		$product->save();
		$product->update_meta_data( '_subscription_period', 'month' );
		$product->save_meta_data();
		$this->extension_active = false;
		$this->forget_product( $product->get_id() );

		return $product->get_id();
	}

	/**
	 * Creates a published variation of a variable subscription product.
	 *
	 * @param int $parent_id Parent product ID.
	 *
	 * @return int
	 */
	private function create_variation( int $parent_id ): int {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( [ 'size' => 'S' ] );
		$variation->set_regular_price( '10' );
		$variation->set_status( 'publish' );
		$variation->save();
		WC_Product_Variable::sync( $parent_id );
		$this->forget_product( $parent_id );
		$this->forget_product( $variation->get_id() );

		return $variation->get_id();
	}

	/**
	 * Drops cached copies of a product so the next load reads the database.
	 *
	 * @param int $product_id Product ID.
	 */
	private function forget_product( int $product_id ) {
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $product_id );
		wp_cache_delete( $product_id, 'post_meta' );
		clean_post_cache( $product_id );
	}
}
