<?php
/**
 * Class Compatibility
 *
 * @package WooCommerce\Payments\Compatibility
 */

namespace WCPay\MultiCurrency;

use WC_Order;
use WC_Order_Refund;
use WCPay\MultiCurrency\Compatibility\BaseCompatibility;
use WCPay\MultiCurrency\Compatibility\WooCommerceBookings;
use WCPay\MultiCurrency\Compatibility\WooCommerceFedEx;
use WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice;
use WCPay\MultiCurrency\Compatibility\WooCommercePreOrders;
use WCPay\MultiCurrency\Compatibility\WooCommerceProductAddOns;
use WCPay\MultiCurrency\Compatibility\WooCommerceSubscriptions;
use WCPay\MultiCurrency\Compatibility\WooCommerceUPS;
use WCPay\MultiCurrency\Compatibility\WooCommerceDeposits;
use WCPay\MultiCurrency\Compatibility\WooCommercePointsAndRewards;

defined( 'ABSPATH' ) || exit;

/**
 * Class that controls Multi-Currency Compatibility.
 */
class Compatibility extends BaseCompatibility {

	/**
	 * Compatibility classes.
	 *
	 * @var array
	 */
	protected $compatibility_classes = [];

	/**
	 * Init the class.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'init', [ $this, 'init_compatibility_classes' ], 11 );

		if ( defined( 'DOING_CRON' ) ) {
			add_filter( 'woocommerce_admin_sales_record_milestone_enabled', [ $this, 'attach_order_modifier' ] );
		}
	}

	/**
	 * Initializes our compatibility classes.
	 *
	 * @return void
	 */
	public function init_compatibility_classes() {
		// Name Your Price 4.0+ unhooks everything in WooCommerceNameYourPrice, so this filter is added here instead.
		if ( $this->is_converting_name_your_price_items() ) {
			add_filter( 'woocommerce_pre_remove_cart_item_from_session', [ $this, 'maybe_remove_name_your_price_cart_item' ], 10, 4 );
		}

		// A cart rebuilt from a subscription keeps the subscription's amounts, so it keeps its currency too, even when
		// only the store currency is enabled. No currency is enabled while Multi-Currency is off, so nothing loads then.
		if ( 1 === count( $this->multi_currency->get_enabled_currencies() ) ) {
			$this->compatibility_classes[] = new WooCommerceSubscriptions( $this->multi_currency, $this->utils );
			return;
		}

		if ( 1 < count( $this->multi_currency->get_enabled_currencies() ) ) {
			$this->compatibility_classes[] = new WooCommerceBookings( $this->multi_currency, $this->utils, $this->multi_currency->get_frontend_currencies() );
			$this->compatibility_classes[] = new WooCommerceFedEx( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommerceNameYourPrice( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommercePreOrders( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommerceProductAddOns( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommerceSubscriptions( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommerceUPS( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommerceDeposits( $this->multi_currency, $this->utils );
			$this->compatibility_classes[] = new WooCommercePointsAndRewards( $this->multi_currency, $this->utils );
		}
	}

	/**
	 * Removes a Name Your Price cart item whose amount was entered in a currency that is no longer enabled.
	 *
	 * The conversion would throw, and reading the amount in another currency would change the price the shopper chose.
	 *
	 * @param bool        $remove      Whether the item is already being removed.
	 * @param string      $_unused_key Cart item key.
	 * @param array       $values      Cart item values from the session.
	 * @param \WC_Product $product     The cart item's product.
	 *
	 * @return bool
	 */
	public function maybe_remove_name_your_price_cart_item( $remove, $_unused_key, $values, $product ) {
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
	 * Returns the compatibility classes.
	 *
	 * @return array
	 */
	public function get_compatibility_classes(): array {
		return $this->compatibility_classes;
	}

	/**
	 * Checks to see if the selected currency needs to be overridden.
	 *
	 * @return mixed Three letter currency code or false if not.
	 */
	public function override_selected_currency() {
		/**
		 * Filters the currency code that should override the selected currency.
		 *
		 * @since 3.3.0
		 *
		 * @param mixed $currency Three letter currency code to use, or false to not override. Default false.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'override_selected_currency', false );
	}

	/**
	 * Deprecated method, please use should_disable_currency_switching.
	 *
	 * @return bool False if it shouldn't be hidden, true if it should.
	 */
	public function should_hide_widgets(): bool {
		wc_deprecated_function( __FUNCTION__, '6.5.0', 'Compatibility::should_disable_currency_switching' );
		return $this->should_disable_currency_switching();
	}

	/**
	 * Checks to see if currency switching should be disabled, such as the widgets and the automatic geolocation switching.
	 *
	 * @return bool False if no, true if yes.
	 */
	public function should_disable_currency_switching(): bool {
		$return = false;

		/**
		 * If the pay_for_order parameter is set, we disable currency switching.
		 *
		 * WooCommerce itself handles all the heavy lifting and verification on the Order Pay page, we just need to
		 * make sure the currency switchers are not displayed. This is due to once the order is created, the currency
		 * itself should remain static.
		 */
		if ( isset( $_GET['pay_for_order'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$return = true;
		}

		// If someone has hooked into the deprecated filter, throw a notice and then apply the filtering.
		if ( has_action( MultiCurrency::FILTER_PREFIX . 'should_hide_widgets' ) ) {
			wc_deprecated_hook( MultiCurrency::FILTER_PREFIX . 'should_hide_widgets', '6.5.0', MultiCurrency::FILTER_PREFIX . 'should_disable_currency_switching' );
			/**
			 * Filters whether the currency switcher widgets should be hidden.
			 *
			 * @deprecated 6.5.0 Use wcpay_multi_currency_should_disable_currency_switching instead.
			 *
			 * @since 3.3.0
			 *
			 * @param bool $return Whether the widgets should be hidden. Default false.
			 */
			$return = apply_filters( MultiCurrency::FILTER_PREFIX . 'should_hide_widgets', $return );
		}

		/**
		 * Filters whether currency switching (widgets and automatic geolocation switching) should be disabled.
		 *
		 * @since 6.6.0
		 *
		 * @param bool $return Whether currency switching should be disabled. Default false.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'should_disable_currency_switching', $return );
	}

	/**
	 * Checks to see if the coupon's amount should be converted.
	 *
	 * @param object $coupon Coupon object to test.
	 *
	 * @return bool True if it should be converted.
	 */
	public function should_convert_coupon_amount( $coupon = null ): bool {
		if ( ! $coupon ) {
			return true;
		}

		/**
		 * Filters whether a coupon's amount should be converted to the selected currency.
		 *
		 * @since 3.3.0
		 *
		 * @param bool   $convert Whether the coupon amount should be converted. Default true.
		 * @param object $coupon  The coupon object being tested.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'should_convert_coupon_amount', true, $coupon );
	}

	/**
	 * Checks to see if the coupon's minimum and maximum amounts should be converted.
	 *
	 * @param object $coupon Coupon object to test.
	 *
	 * @return bool True if they should be converted.
	 */
	public function should_convert_coupon_min_max_amount( $coupon = null ): bool {
		if ( ! $coupon ) {
			return true;
		}

		/**
		 * Filters whether a coupon's minimum and maximum amounts should be converted to the selected currency.
		 *
		 * @since 11.3.0
		 *
		 * @param bool   $convert Whether the minimum and maximum amounts should be converted. Default true.
		 * @param object $coupon  The coupon object being tested.
		 */
		return (bool) apply_filters( MultiCurrency::FILTER_PREFIX . 'should_convert_coupon_min_max_amount', true, $coupon );
	}

	/**
	 * Checks to see if the product's price should be converted.
	 *
	 * @param object $product Product object to test.
	 *
	 * @return bool True if it should be converted.
	 */
	public function should_convert_product_price( $product = null ): bool {
		if ( ! $product ) {
			return true;
		}

		/**
		 * Filters whether a product's price should be converted to the selected currency.
		 *
		 * @since 3.3.0
		 *
		 * @param bool   $convert Whether the product price should be converted. Default true.
		 * @param object $product The product object being tested.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'should_convert_product_price', true, $product );
	}

	/**
	 * Checks to see if the shipping cost should be converted.
	 *
	 * @param object $shipping_method Shipping method object to test.
	 *
	 * @return bool True if it should be converted.
	 */
	public function should_convert_shipping_amount( $shipping_method = null ): bool {
		if ( ! $shipping_method ) {
			return true;
		}

		/**
		 * Filters whether a shipping rate's cost should be converted to the selected currency.
		 *
		 * Some shipping methods (such as live-rate plugins) return costs that are already
		 * converted to the customer's currency. Converting again would double-convert the cost.
		 * Returning false also skips converting a flat-rate cost formula's cart cost back to the
		 * store currency before the formula is evaluated.
		 *
		 * @since 10.10.0
		 *
		 * @param bool   $convert         Whether the shipping cost should be converted. Default true.
		 * @param object $shipping_method The shipping method object adding the rate.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'should_convert_shipping_amount', true, $shipping_method );
	}

	/**
	 * Determines if the store currency should be returned or not.
	 *
	 * @return bool
	 */
	public function should_return_store_currency(): bool {
		/**
		 * Filters whether the store's default currency should be returned instead of the selected currency.
		 *
		 * @since 3.2.0
		 *
		 * @param bool $return_store_currency Whether to return the store currency. Default false.
		 */
		return apply_filters( MultiCurrency::FILTER_PREFIX . 'should_return_store_currency', false );
	}

	/**
	 * This filter is called when the best sales day logic is called. We use it to add another filter which will
	 * convert the order prices used in this inbox notification.
	 *
	 * @param bool $arg Whether or not the best sales day logic should execute. We will just return this as is to
	 * respect the existing behaviour.
	 *
	 * @return bool
	 */
	public function attach_order_modifier( $arg ) {
		// Attach our filter to modify the order prices.
		add_filter( 'woocommerce_order_query', [ $this, 'convert_order_prices' ] );

		// This will be a bool value indication whether the best day logic should be run. Let's just return it as is.
		return $arg;
	}

	/**
	 * When a request is made by the "Best Sales Day" Inbox notification, we want to hook into this and convert
	 * the order totals to the store default currency.
	 *
	 * @param WC_Order[]|WC_Order_Refund[] $results The results returned by the orders query.
	 *
	 * @return array|object of WC_Order objects
	 */
	public function convert_order_prices( $results ) {
		$backtrace_calls = [
			'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
			'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
		];

		// If the results are not an array, or if the call we're expecting isn't in the backtrace, then just do nothing and return the results.
		if ( ! is_array( $results ) || ! $this->utils->is_call_in_backtrace( $backtrace_calls ) ) {
			return $results;
		}

		$default_currency = $this->multi_currency->get_default_currency();
		if ( ! $default_currency ) {
			return $results;
		}

		foreach ( $results as $order ) {
			if ( ! $order ||
				$order->get_currency() === $default_currency->get_code() ||
				! $order->get_meta( '_wcpay_multi_currency_order_exchange_rate', true ) ||
				$order->get_meta( '_wcpay_multi_currency_order_default_currency', true ) !== $default_currency->get_code()
			) {
				continue;
			}

			$exchange_rate = $order->get_meta( '_wcpay_multi_currency_order_exchange_rate', true );
			$order->set_total( wc_format_decimal( $order->get_total() * ( 1 / $exchange_rate ), wc_get_price_decimals() ) );
		}

		remove_filter( 'woocommerce_order_query', [ $this, 'convert_order_prices' ] );

		return $results;
	}

	/**
	 * Whether Name Your Price cart items are converted with Multi-Currency's rates.
	 *
	 * Name Your Price 4.0+ converts them whenever Multi-Currency is on. Before 4.0, WooCommerceNameYourPrice does, and it
	 * loads only with two or more enabled currencies. Otherwise the item's currency may belong to another plugin.
	 *
	 * @return bool
	 */
	private function is_converting_name_your_price_items(): bool {
		if ( ! class_exists( 'WC_Name_Your_Price' ) ) {
			return false;
		}

		$minimum_currencies = WooCommerceNameYourPrice::has_own_multi_currency_support() ? 1 : 2;

		return count( $this->multi_currency->get_enabled_currencies() ) >= $minimum_currencies;
	}
}
