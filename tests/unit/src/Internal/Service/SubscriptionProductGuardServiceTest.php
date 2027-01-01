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
 * mocked, hides classes and API from the guard. A stopped extension keeps its classes loadable but has no API.
 */
class SubscriptionProductGuardServiceTest extends WCPAY_UnitTestCase {
	const ENGINE_CLASSES = [ 'WC_Product_Subscription', 'WC_Product_Variable_Subscription' ];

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
		$this->assertSame( 'not an array', $this->guard->keep_stored_type_selectable( 'not an array' ) );
		$this->assertFalse( $this->guard->filter_admin_product_search( false ) );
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
