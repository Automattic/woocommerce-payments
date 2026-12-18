<?php
/**
 * Class WooCommerceNameYourPrice
 *
 * @package WCPay\MultiCurrency\Compatibility
 */

namespace WCPay\MultiCurrency\Compatibility;

use WCPay\MultiCurrency\Logger;
use WCPay\MultiCurrency\MultiCurrency;

/**
 * Class that controls Multi Currency Compatibility with WooCommerce Name Your Price Plugin.
 */
class WooCommerceNameYourPrice extends BaseCompatibility {

	const NYP_CURRENCY = '_wcpay_multi_currency_nyp_currency';

	/**
	 * Init the class.
	 *
	 * @return  void
	 */
	public function init() {
		// Add needed actions and filters if Name Your Price is active.
		if ( class_exists( 'WC_Name_Your_Price' ) ) {
			/*
			 * Multi-currency support was added to WooCommerce Name Your Price in version 4.0.0.
			 *
			 * This prevents the loading of the compatibility class for Name Your Price in
			 * versions that provide their own multi-currency support.
			 *
			 * @see https://github.com/Automattic/woocommerce-payments/issues/12228
			 */
			if ( function_exists( 'WC_Name_Your_Price' ) ) {
				$nyp = WC_Name_Your_Price();
				if ( isset( $nyp->version ) && version_compare( $nyp->version, '4.0.0', '>=' ) ) {
					return;
				}
			}

			// Cart items keep these with any number of enabled currencies: an amount entered or converted while another
			// currency was enabled must not be read in the store currency, nor converted a second time.
			add_filter( 'woocommerce_pre_remove_cart_item_from_session', [ $this, 'maybe_remove_cart_item' ], 10, 4 );
			add_filter( 'woocommerce_get_cart_item_from_session', [ $this, 'convert_cart_currency' ], 20, 2 );
			add_filter( MultiCurrency::FILTER_PREFIX . 'should_convert_product_price', [ $this, 'should_convert_product_price' ], 50, 2 );

			if ( 2 > count( $this->multi_currency->get_enabled_currencies() ) ) {
				return;
			}

			// Convert meta prices.
			add_filter( 'wc_nyp_raw_minimum_price', [ $this, 'get_nyp_prices' ] );
			add_filter( 'wc_nyp_raw_maximum_price', [ $this, 'get_nyp_prices' ] );
			add_filter( 'wc_nyp_raw_suggested_price', [ $this, 'get_nyp_prices' ] );

			// Maybe translate cart prices.
			add_filter( 'woocommerce_add_cart_item_data', [ $this, 'add_initial_currency' ], 20, 3 );

			// Convert cart editing price.
			add_filter( 'wc_nyp_edit_in_cart_args', [ $this, 'edit_in_cart_args' ], 10, 2 );
			add_filter( 'wc_nyp_get_initial_price', [ $this, 'get_initial_price' ], 10, 3 );
		}
	}

	/**
	 * Converts the min/max/suggested prices of Name Your Price extension.
	 *
	 * @param mixed $price   The price to be filtered.
	 * @return mixed         The price as a string or float.
	 */
	public function get_nyp_prices( $price ) {
		return ! $price ? $price : $this->multi_currency->get_price( $price, 'product' );
	}

	/**
	 * Store the inintial currency when item is added.
	 *
	 * @param array $cart_item Extra cart item data being passed to the cart item.
	 * @param int   $product_id The id of the product being added to the cart.
	 * @param int   $variation_id The id of the variation being added to the cart.
	 *
	 * @return array
	 */
	public function add_initial_currency( $cart_item, $product_id, $variation_id ) {

		$nyp_id = $variation_id ? $variation_id : $product_id;

		if ( class_exists( '\WC_Name_Your_Price_Helpers' ) && \WC_Name_Your_Price_Helpers::is_nyp( $nyp_id ) && isset( $cart_item['nyp'] ) ) {
			$currency                  = $this->multi_currency->get_selected_currency();
			$cart_item['nyp_currency'] = $currency->get_code();
			$cart_item['nyp_original'] = $cart_item['nyp'];
		}

		return $cart_item;
	}

	/**
	 * Removes a cart item whose amount was entered in a currency that is no longer enabled.
	 *
	 * The amount cannot be converted, and reading it in another currency would change the price the shopper chose.
	 *
	 * @param bool        $remove    Whether the item is already being removed.
	 * @param string      $_unused_key Cart item key.
	 * @param array       $values    Cart item values from the session.
	 * @param \WC_Product $product   The cart item's product.
	 *
	 * @return bool
	 */
	public function maybe_remove_cart_item( $remove, $_unused_key, $values, $product ) {
		if ( $remove || ! isset( $values['nyp_original'], $values['nyp_currency'] ) ) {
			return $remove;
		}

		$currency_code = $values['nyp_currency'];
		if ( $currency_code === $this->multi_currency->get_selected_currency()->get_code()
			|| isset( $this->multi_currency->get_enabled_currencies()[ $currency_code ] ) ) {
			return false;
		}

		Logger::notice( sprintf( 'Removed a Name Your Price cart item entered in %s, which is no longer enabled.', $currency_code ) );
		wc_add_notice(
			sprintf(
				/* translators: 1: product name, 2: product URL */
				__( '%1$s was removed from your cart because its price was entered in a currency this store no longer accepts. You can <a href="%2$s">add it again</a>.', 'woocommerce-payments' ),
				esc_html( $product->get_name() ),
				esc_url( $product->get_permalink() )
			),
			'notice'
		);

		return true;
	}

	/**
	 * Switch the cart price when currency changes.
	 * Do not convert price if in the same currency as when added to the cart.
	 * This prevevents USD > EUR > USD style conversions and potential rounding problems.
	 *
	 * @param array $cart_item Cart item array.
	 * @param array $_unused_values Cart item values e.g. quantity and product_id.
	 *
	 * @return array
	 */
	public function convert_cart_currency( $cart_item, $_unused_values ) {

		if ( function_exists( 'WC_Name_Your_Price' ) && isset( $cart_item['nyp_original'] ) && isset( $cart_item['nyp_currency'] ) ) {

			// Store the original currency in $product meta.
			$cart_item['data']->update_meta_data( self::NYP_CURRENCY, $cart_item['nyp_currency'] );

			$selected_currency = $this->multi_currency->get_selected_currency();

			// If the currency is currently the same as at time price entered, restore NYP to original value.
			if ( $cart_item['nyp_currency'] === $selected_currency->get_code() ) {
				$cart_item['nyp'] = $cart_item['nyp_original'];
			} else {

				$from_currency = $cart_item['nyp_currency'];
				$raw_price     = $cart_item['nyp_original'];

				$cart_item['nyp'] = $this->multi_currency->get_raw_conversion( $raw_price, $selected_currency->get_code(), $from_currency );
			}

			$cart_item = WC_Name_Your_Price()->cart->set_cart_item( $cart_item );
		}

		return $cart_item;
	}

	/**
	 * Checks to see if the product's price should be converted.
	 *
	 * @param bool   $should_convert Whether to convert the product's price or not. Default is true.
	 * @param object $product        Product object to test.
	 *
	 * @return bool True if it should be converted.
	 */
	public function should_convert_product_price( bool $should_convert, $product ): bool {
		// If it's already false, return it.
		if ( ! $should_convert ) {
			return $should_convert;
		}

		$currency = $this->multi_currency->get_selected_currency();

		// Check for cart items to see if they are in the original currency.
		if ( $currency->get_code() === $product->get_meta( self::NYP_CURRENCY ) ) {
			$should_convert = false;
		}

		// Check to see if the product is a NYP product.
		if ( class_exists( '\WC_Name_Your_Price_Helpers' ) && \WC_Name_Your_Price_Helpers::is_nyp( $product ) ) {
			return false;
		}

		return $should_convert;
	}

	/**
	 * Add currency to cart edit link.
	 *
	 * @param array $args      The cart args.
	 * @param array $_unused_cart_item The current cart item.
	 *
	 * @return array
	 */
	public function edit_in_cart_args( $args, $_unused_cart_item ) {
		$args['nyp_currency'] = $this->multi_currency->get_selected_currency()->get_code();
		return $args;
	}

	/**
	 * Maybe convert any prices being edited from the cart
	 *
	 * @param string $initial_price The initial price.
	 * @param mixed  $product       The product being queried.
	 * @param string $suffix        The suffix needed for composites and bundles.
	 *
	 * @return float|string
	 */
	public function get_initial_price( $initial_price, $product, $suffix ) {

		if ( isset( $_REQUEST[ 'nyp_raw' . $suffix ] ) && isset( $_REQUEST['nyp_currency'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			$from_currency = wc_clean( wp_unslash( $_REQUEST['nyp_currency'] ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw_price     = (float) wc_clean( wp_unslash( $_REQUEST[ 'nyp_raw' . $suffix ] ) );  // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			$selected_currency = $this->multi_currency->get_selected_currency();

			// nyp_currency comes from the URL and can name any code, so convert only from an enabled currency.
			$from_currency = is_string( $from_currency ) ? strtoupper( $from_currency ) : '';
			if ( $from_currency !== $selected_currency->get_code() && isset( $this->multi_currency->get_enabled_currencies()[ $from_currency ] ) ) {
				$initial_price = $this->multi_currency->get_raw_conversion( $raw_price, $selected_currency->get_code(), $from_currency );
			}
		}

		return $initial_price;
	}
}
