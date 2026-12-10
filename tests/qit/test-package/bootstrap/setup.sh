#!/bin/bash
# QIT Bootstrap Setup for WooPayments E2E Tests
#
# This script runs before tests to configure the plugin environment.

set -euo pipefail
IFS=$'\n\t'

# wordpress.org downloads flake on CI; retry them before failing the bootstrap.
retry() {
    local attempt=1
    local exit_code
    while true; do
        "$@" && return 0
        exit_code=$?
        if (( attempt >= 3 )); then
            return "$exit_code"
        fi
        echo "Warning: attempt ${attempt}/3 failed (exit ${exit_code}); retrying in 10s: $*" >&2
        sleep 10
        attempt=$(( attempt + 1 ))
    done
}

echo "Setting up WooPayments for E2E testing..."

# Ensure environment is marked as development so dev-only CLI commands are available.
wp config set WP_ENVIRONMENT_TYPE development --quiet 2>/dev/null || true

# Log PHP errors to wp-content/debug.log, not the page: qit-e2e-run.yml prints fatals from that log.
wp config set WP_DEBUG true --raw --type=constant --quiet || echo "Warning: unable to set WP_DEBUG."
wp config set WP_DEBUG_DISPLAY false --raw --type=constant --quiet || echo "Warning: unable to set WP_DEBUG_DISPLAY."
wp config set WP_DEBUG_LOG true --raw --type=constant --quiet || echo "Warning: unable to set WP_DEBUG_LOG."

# Match the legacy E2E site title; the home page test and the dispute cover letter read it.
wp option update blogname "WooPayments E2E site" --quiet || echo "Warning: unable to set the site title."

# Enable WooPayments dev mode via constant (required for payment processing in test environment).
wp config set WCPAY_DEV_MODE true --raw --type=constant --quiet 2>/dev/null || true

# WooCommerce only turns HPOS on for a new shop when all its install-time checks pass, so some QIT
# environments start with orders stored as posts. The subscriptions tests open HPOS-only admin pages.
echo "Enabling HPOS..."
wp wc hpos enable --ignore-plugin-compatibility || echo "Warning: unable to enable HPOS."
wp wc hpos status || true

# Install WordPress importer and import sample products.
echo "Installing WordPress importer for sample data..."
if ! wp plugin is-installed wordpress-importer >/dev/null 2>&1; then
    retry wp plugin install wordpress-importer --activate
else
    wp plugin activate wordpress-importer
fi

WC_SAMPLE_DATA_PATH=$(wp eval 'echo trailingslashit( WP_CONTENT_DIR ) . "plugins/woocommerce/sample-data/sample_products.xml";' 2>/dev/null)
if [ -z "$WC_SAMPLE_DATA_PATH" ]; then
    echo "Unable to resolve WooCommerce sample data path; skipping import."
else
    if [ -f "$WC_SAMPLE_DATA_PATH" ]; then
        echo "Importing WooCommerce sample products from $WC_SAMPLE_DATA_PATH ..."
        wp import "$WC_SAMPLE_DATA_PATH" --authors=skip
    else
        echo "Sample data file not found at $WC_SAMPLE_DATA_PATH; skipping import."
    fi
fi

# Import WooCommerce Subscriptions products if the plugin is installed.
echo "Checking for WooCommerce Subscriptions plugin..."
if wp plugin is-installed woocommerce-subscriptions 2>/dev/null; then
    echo "WooCommerce Subscriptions detected - configuring settings..."

    # Allow multiple subscriptions to be purchased in a single order.
    # This is required for testing scenarios where customers buy multiple subscription products.
    wp option update woocommerce_subscriptions_multiple_purchase "yes"
    echo "Enabled multiple subscription purchases."

    # Import subscription products.
    echo "Importing subscription products..."
    WC_SUBSCRIPTIONS_DATA_PATH="./bootstrap/wc-subscription-products.xml"

    if [ -f "$WC_SUBSCRIPTIONS_DATA_PATH" ]; then
        wp import "$WC_SUBSCRIPTIONS_DATA_PATH" --authors=skip
        echo "Subscription products imported successfully."
    else
        echo "Warning: Subscription products XML not found at $WC_SUBSCRIPTIONS_DATA_PATH"
    fi
else
    echo "WooCommerce Subscriptions not installed - skipping subscription products import."
fi

# Ensure WooCommerce core pages exist and configure checkout/cart.
echo "Ensuring WooCommerce core pages exist..."
wp wc --user=admin tool run install_pages >/dev/null 2>&1 || true

CHECKOUT_PAGE_ID=$(wp option get woocommerce_checkout_page_id)
CART_PAGE_ID=$(wp option get woocommerce_cart_page_id)

if [ -z "$CHECKOUT_PAGE_ID" ] || [ "$CHECKOUT_PAGE_ID" = "0" ]; then
    CHECKOUT_PAGE_ID=$(wp post list --post_type=page --name=checkout --field=ID --format=ids)
fi

if [ -z "$CART_PAGE_ID" ] || [ "$CART_PAGE_ID" = "0" ]; then
    CART_PAGE_ID=$(wp post list --post_type=page --name=cart --field=ID --format=ids)
fi

# Default to shortcode-based templates for classic checkout/cart flows.
if [ -n "${CHECKOUT_PAGE_ID}" ] && [ -n "${CART_PAGE_ID}" ]; then
    echo "Configuring classic checkout and cart pages..."

    CHECKOUT_SHORTCODE="<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->"
    CART_SHORTCODE="<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->"

    # Provision a dedicated WooCommerce Blocks checkout clone if it does not exist yet.
    CHECKOUT_WCB_PAGE_ID=$(wp post list --post_type=page --name=checkout-wcb --field=ID --format=ids)
    if [ -z "$CHECKOUT_WCB_PAGE_ID" ]; then
        echo "Creating WooCommerce Blocks checkout page..."
        CHECKOUT_WCB_PAGE_ID=$(wp post create \
            --from-post="$CHECKOUT_PAGE_ID" \
            --post_type=page \
            --post_title="Checkout WCB" \
            --post_status=publish \
            --post_name="checkout-wcb" \
            --porcelain)
    else
        echo "WooCommerce Blocks checkout page already exists (ID: $CHECKOUT_WCB_PAGE_ID)."
    fi

    wp post update "$CART_PAGE_ID" --post_content="$CART_SHORTCODE"
    wp post update "$CHECKOUT_PAGE_ID" --post_content="$CHECKOUT_SHORTCODE"
    wp post meta update "$CHECKOUT_PAGE_ID" _wp_page_template "template-fullwidth.php" >/dev/null 2>&1 || true
    if [ -n "$CHECKOUT_WCB_PAGE_ID" ]; then
        wp post meta update "$CHECKOUT_WCB_PAGE_ID" _wp_page_template "template-fullwidth.php" >/dev/null 2>&1 || true
    fi
fi

# Ensure option points to the classic checkout page.
if [ -n "$CHECKOUT_PAGE_ID" ]; then
    wp option update woocommerce_checkout_page_id "$CHECKOUT_PAGE_ID"
fi

# Configure WooCommerce checkout settings.
wp option update woocommerce_currency "USD"
wp option update woocommerce_enable_guest_checkout "yes"
wp option update woocommerce_force_ssl_checkout "no"
wp option set woocommerce_checkout_company_field "optional" --quiet 2>/dev/null || true
wp option set woocommerce_coming_soon "no" --quiet 2>/dev/null || true
wp option set woocommerce_store_pages_only "no" --quiet 2>/dev/null || true

# Create test users.
echo "Creating test users..."

wp user create customer customer@woocommercecoree2etestsuite.com \
    --role=customer \
    --user_pass=password \
    --first_name="Jane" \
    --last_name="Smith" \
    --quiet 2>/dev/null || wp user update customer --user_pass=password --quiet

wp user create subscriptions-customer subscriptions-customer@woocommercecoree2etestsuite.com \
    --role=customer \
    --user_pass=password \
    --first_name="Sub" \
    --last_name="Customer" \
    --quiet 2>/dev/null || wp user update subscriptions-customer --user_pass=password --quiet

wp user create editor editor@woocommercecoree2etestsuite.com \
    --role=editor \
    --user_pass=password \
    --first_name="Ed" \
    --last_name="Itor" \
    --quiet 2>/dev/null || wp user update editor --user_pass=password --quiet

echo "Test users created (customer, subscriptions-customer, editor)."

# Create test coupons.
echo "Resetting coupons and creating standard free coupon..."
wp post delete $(wp post list --post_type=shop_coupon --format=ids) --force --quiet 2>/dev/null || true
wp db query "DELETE FROM wp_postmeta WHERE post_id NOT IN (SELECT ID FROM wp_posts)" --skip-column-names 2>/dev/null || true
wp wc --user=admin shop_coupon create \
    --code=free \
    --amount=100 \
    --discount_type=percent \
    --individual_use=true \
    --free_shipping=true

echo "Test coupons created (free)."

# Configure WooPayments.
echo "Setting up WooPayments configuration..."

# Ensure Storefront theme is active for consistent storefront markup.
if ! wp theme is-installed storefront > /dev/null 2>&1; then
    retry wp theme install storefront --force
fi
wp theme activate storefront

# The site-editor checkout and currency switcher tests switch to a block theme.
if ! wp theme is-installed twentytwentyfour > /dev/null 2>&1; then
    retry wp theme install twentytwentyfour
fi

# WooCommerce only applies Storefront's 3x4 product grid on `after_switch_theme`, which never fires
# when Storefront is already active, leaving the 4x4 default. Product page numbers in the config
# assume 12 products per page.
wp option update woocommerce_catalog_columns 3
wp option update woocommerce_catalog_rows 4

# Enable WooPayments settings.
echo "Enabling WooPayments settings..."
wp option set woocommerce_woocommerce_payments_settings --format=json '{"enabled":"yes"}'

# Install the ECE test-proxy mu-plugin; it fakes the Apple/Google/Amazon Pay
# wallet sheet that headless Playwright can't drive. WPMU_PLUGIN_DIR is a PHP
# constant the shell can't resolve, so base64 the local files and let `wp eval`
# write them where WP knows the path. WordPress only auto-loads
# top-level mu-plugin PHP, so the loader sits at the root and reads its sibling
# proxy/ dir. `tr -d '\n'` keeps each blob single-line so the shell var stays safe.
echo "Installing ECE test-proxy mu-plugin..."
PHP_B64=$(base64 < ./bootstrap/mu-plugins/wcpay-ece-test-proxy.php | tr -d '\n')
JS_B64=$(base64 < ./bootstrap/mu-plugins/wcpay-ece-test-proxy/proxy.js | tr -d '\n')
wp eval "
\$mu = WPMU_PLUGIN_DIR;
wp_mkdir_p( \$mu . '/wcpay-ece-test-proxy' );
if ( false === file_put_contents( \$mu . '/wcpay-ece-test-proxy.php', base64_decode( '$PHP_B64' ) ) ) { WP_CLI::error( 'Failed to write ECE proxy loader to ' . \$mu ); }
if ( false === file_put_contents( \$mu . '/wcpay-ece-test-proxy/proxy.js', base64_decode( '$JS_B64' ) ) ) { WP_CLI::error( 'Failed to write ECE proxy script to ' . \$mu ); }
"

# Check required environment variables for Jetpack authentication.
if [ -n "${E2E_JP_SITE_ID:-}" ] && [ -n "${E2E_JP_BLOG_TOKEN:-}" ] && [ -n "${E2E_JP_USER_TOKEN:-}" ]; then
    echo "Configuring WooPayments with Jetpack authentication..."
    wp eval-file ./bootstrap/qit-jetpack-connection.php
    echo "WooPayments connection configured - account data fetched from server."
else
    echo "No Jetpack credentials configured - WooPayments will show Connect screen."
    echo ""
    echo "For connectivity testing, set in tests/qit/config/local.env:"
    echo "  E2E_JP_SITE_ID=123456789"
    echo "  E2E_JP_BLOG_TOKEN=123.ABC.QIT"
    echo "  E2E_JP_USER_TOKEN=123.ABC.QIT.1"
    echo ""
fi

# Display current setup status.
echo ""
echo "Current WooPayments setup status:"
wp eval-file ./bootstrap/qit-jetpack-status.php

# Enable development/test mode for better testing experience.
wp option set wcpay_dev_mode 1 --quiet 2>/dev/null || true
wp option set wcpaydev_proxy 0 --quiet 2>/dev/null || true
wp option set wcpay_should_redirect_to_onboarding 0 --quiet 2>/dev/null || true

# Disable rate limiters for E2E testing (matches legacy E2E setup).
echo "Disabling rate limiters for E2E testing..."
wp option set wcpay_session_rate_limiter_disabled_wcpay_card_declined_registry yes --quiet 2>/dev/null || true

# Disable client-side card testing protection by setting the option.
# This is also handled in test specs, but pre-setting it ensures consistency.
wp option set wcpaydev_force_card_testing_protection_on 0 --quiet 2>/dev/null || true

# Include test orders in analytics data (WC 10.7+ excludes _wcpay_mode=test orders by default).
wp eval 'wp_mkdir_p( WPMU_PLUGIN_DIR ); file_put_contents( WPMU_PLUGIN_DIR . "/qit-include-test-orders-in-analytics.php", "<?php\nadd_filter( \"woocommerce_analytics_is_test_order\", \"__return_false\" );\n" );' 2>/dev/null || true

# The card-testing and disconnected helpers in utils/devtools.ts need the Dev Tools hooks.
echo "Installing the Dev Tools equivalents mu-plugin..."
wp eval 'wp_mkdir_p( WPMU_PLUGIN_DIR ); if ( ! copy( "./bootstrap/qit-dev-tools-equivalents.php", WPMU_PLUGIN_DIR . "/qit-dev-tools-equivalents.php" ) ) { WP_CLI::error( "Unable to install the Dev Tools equivalents mu-plugin." ); }'

# Disable WooCommerce tour dialogs that interfere with tests.
wp option set woocommerce_orders_report_date_tour_shown yes --quiet 2>/dev/null || true

echo "WooPayments E2E setup complete."

echo ""
echo "=== Setup Complete ==="
echo "Client-side rate limiters and card testing protection have been disabled."
echo ""
echo "If you still see 'Card testing attempt detected' errors, the test account"
echo "may need additional server-side configuration. Contact the payments team."
echo "======================="
