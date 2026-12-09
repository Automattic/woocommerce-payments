#!/usr/bin/env bash

# The "base store": WordPress, WooCommerce, themes, shop pages, sample products
# and test users. Nothing here depends on the WooPayments revision under test,
# so CI can snapshot it once per PHP/WordPress/WooCommerce version and restore
# it in later jobs instead of rebuilding it with ~50 WP-CLI calls.
#
# Sourced by setup.sh, which provides the output helpers, retry, cli/cli_debug,
# handle_permissions and the user variables.
#
# Snapshots are opt-in: set E2E_BASE_STORE_DIR to a directory. On a miss, setup
# builds the base store as usual and saves the snapshot there; on a hit, it
# restores it. The directory holds:
#   manifest      one key=value per line: wp=<core version>, wc=<WooCommerce version>, php=<PHP version>
#   db.sql        `wp db export` of the base store
#   files.tar.gz  docker/wordpress, without the plugins setup mounts from the host

BASE_STORE_WP_ROOT="$E2E_ROOT/docker/wordpress"

# Run a command with sudo on Linux, where the WordPress files belong to
# www-data, and directly on macOS (same split as handle_permissions).
base_store_privileged() {
	if [[ "$(uname)" == "Darwin" ]]; then
		"$@"
	else
		sudo "$@"
	fi
}

run_base_store_setup() {
	# ─── WordPress setup ─────────────────────────────────────────────────────────

	section "WordPress setup"

	info "Installing WordPress core..."
	cli wp core install \
		--path=/var/www/html \
		--url="$SITE_URL" \
		--title="$SITE_TITLE" \
		--admin_name="${WP_ADMIN-admin}" \
		--admin_password="${WP_ADMIN_PASSWORD-password}" \
		--admin_email="${WP_ADMIN_EMAIL-admin@example.com}" \
		--skip-email

	if [[ -n "$E2E_WP_VERSION" && "$E2E_WP_VERSION" != "latest" ]]; then
		info "Installing WordPress ${E2E_WP_VERSION}..."
		retry cli wp core update --version="$E2E_WP_VERSION" --force --quiet
	else
		info "Updating WordPress to latest..."
		retry cli wp core update --quiet
	fi

	cli wp core update-db --quiet

	# Keep notices out of rendered pages even when verbose setup output is enabled.
	cli wp config set WP_DEBUG_DISPLAY false --raw
	cli wp config set WP_DEBUG_LOG true --raw

	cli wp config set DISABLE_JETPACK_ACCOUNT_PROTECTION true --raw

	info "Configuring permalinks..."
	cli wp rewrite structure '/%postname%/'
	cli wp rewrite flush --hard

	success "WordPress installed"

	# ─── WooCommerce ──────────────────────────────────────────────────────────────

	section "WooCommerce"

	info "Installing WordPress Importer..."
	retry cli wp plugin install wordpress-importer --activate

	if [[ -n "$E2E_WC_VERSION" && $E2E_WC_VERSION != 'latest' ]]; then
		info "Installing WooCommerce ${E2E_WC_VERSION}..."
		retry cli wp plugin install woocommerce --version="$E2E_WC_VERSION" --activate
	else
		info "Installing latest WooCommerce..."
		retry cli wp plugin install woocommerce --activate
	fi

	info "Installing REST API auth plugin..."
	# Prefer the zip cached by CI (see env-setup action); fall back to GitHub.
	if [[ -f "${E2E_ROOT}/.cache/basic-auth.zip" ]]; then
		retry cli wp plugin install /var/www/html/wp-content/plugins/woocommerce-payments/tests/e2e/.cache/basic-auth.zip --activate --force
	else
		retry cli wp plugin install https://github.com/WP-API/Basic-Auth/archive/master.zip --activate --force
	fi

	info "Installing themes..."
	retry cli wp theme install storefront --activate
	retry cli wp theme install twentytwentyfour

	info "Configuring WooCommerce settings and shop pages..."
	wp_batch option set woocommerce_store_address "60 29th Street"
	wp_batch option set woocommerce_store_address_2 "#343"
	wp_batch option set woocommerce_store_city "San Francisco"
	wp_batch option set woocommerce_default_country "US:CA"
	wp_batch option set woocommerce_store_postcode "94110"
	wp_batch option set woocommerce_currency "USD"
	wp_batch option set woocommerce_product_type "both"
	wp_batch option set woocommerce_allow_tracking "no"
	wp_batch option set woocommerce_enable_signup_and_login_from_checkout "yes"
	wp_batch option set woocommerce_onboarding_profile --format=json '{"skipped":true}'
	wp_batch option set woocommerce_coming_soon "no"
	wp_batch option set woocommerce_checkout_company_field "optional"
	wp_batch wc --user=admin tool run install_pages
	wp_batch_run

	INSTALLED_WC_VERSION=$(cli_debug wp plugin get woocommerce --field=version)

	# Workaround for WC > 8.3: use shortcode-based cart & checkout pages.
	if version_gte "$INSTALLED_WC_VERSION" 8.3; then
		info "Setting up shortcode checkout pages (WC > 8.3)..."
		local cart_page_id checkout_page_id checkout_wcb_page_id
		cart_page_id=$(cli_debug wp option get woocommerce_cart_page_id)
		checkout_page_id=$(cli_debug wp option get woocommerce_checkout_page_id)

		cli wp post create --from-post="$checkout_page_id" --post_type="page" --post_title="Checkout WCB" --post_status="publish" --post_name="checkout-wcb"
		checkout_wcb_page_id=$(cli_debug wp post url-to-id checkout-wcb)

		# Not batched: `wp post update` exits the process even on success (see wp-cli-batch.php).
		cli wp post update "$cart_page_id" --post_content="<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->"
		cli wp post update "$checkout_page_id" --post_content="<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->"
		cli wp post meta update "$checkout_page_id" _wp_page_template "template-fullwidth.php"
		cli wp post meta update "$checkout_wcb_page_id" _wp_page_template "template-fullwidth.php"
	fi

	info "Importing sample data..."
	cli wp import wp-content/plugins/woocommerce/sample-data/sample_products.xml --authors=skip

	success "WooCommerce configured (v${INSTALLED_WC_VERSION})"

	# ─── User accounts ───────────────────────────────────────────────────────────

	section "User accounts"

	info "Setting up test accounts..."
	cli wp user delete "$WC_CUSTOMER_USERNAME" --yes 2>/dev/null || true
	cli wp user delete "$WC_CUSTOMER_EMAIL" --yes 2>/dev/null || true
	cli wp user delete "$WC_GUEST_EMAIL" --yes 2>/dev/null || true
	cli wp user delete "$WP_EDITOR" --yes 2>/dev/null || true
	cli wp user delete "$WP_EDITOR_EMAIL" --yes 2>/dev/null || true
	cli wp user create "$WC_CUSTOMER_USERNAME" "$WC_CUSTOMER_EMAIL" --role=customer --user_pass="$WC_CUSTOMER_PASSWORD"
	cli wp user create "$WP_EDITOR" "$WP_EDITOR_EMAIL" --role=editor --user_pass="$WP_EDITOR_PASSWORD"

	success "Test accounts created (admin, customer, editor)"
}

base_store_snapshot_available() {
	[[ -n "$E2E_BASE_STORE_DIR" ]] \
		&& [[ -f "$E2E_BASE_STORE_DIR/manifest" ]] \
		&& [[ -f "$E2E_BASE_STORE_DIR/db.sql" ]] \
		&& [[ -f "$E2E_BASE_STORE_DIR/files.tar.gz" ]]
}

base_store_tree_is_empty() {
	[[ ! -d "$BASE_STORE_WP_ROOT" || -z "$(ls -A "$BASE_STORE_WP_ROOT" 2>/dev/null)" ]]
}

# base_store_manifest_value <key>: prints a value (wp, wc, php) from the manifest.
base_store_manifest_value() {
	sed -n "s/^$1=//p" "$E2E_BASE_STORE_DIR/manifest"
}

# Must run before the WordPress container starts: the image copies a fresh
# WordPress into an empty /var/www/html, but leaves an existing one alone.
# setup.sh records BASE_STORE_TREE_WAS_EMPTY first.
restore_base_store_files() {
	if [[ "$BASE_STORE_TREE_WAS_EMPTY" != true ]]; then
		warn "Not restoring the base store snapshot: $BASE_STORE_WP_ROOT is not empty. Building the base store instead."
		return 1
	fi

	info "Restoring base store files ($(grep -E '^(wp|wc|php)=' "$E2E_BASE_STORE_DIR/manifest" | tr '\n' ' '))..."
	# Called from an `if`, where `set -e` does not apply: check each step.
	if ! mkdir -p "$BASE_STORE_WP_ROOT" \
		|| ! base_store_privileged tar --same-owner -xzpf "$E2E_BASE_STORE_DIR/files.tar.gz" -C "$BASE_STORE_WP_ROOT"; then
		warn "Could not extract the base store snapshot. Building the base store instead."
		base_store_privileged rm -rf "$BASE_STORE_WP_ROOT"
		return 1
	fi
	success "Base store files restored"
}

restore_base_store_db() {
	info "Importing base store database..."
	cli wp db import - --skip_ssl < "$E2E_BASE_STORE_DIR/db.sql"
	# The manifest records the versions installed in this exact tree and database.
	INSTALLED_WC_VERSION=$(base_store_manifest_value wc)
	success "Base store restored"
}

save_base_store_snapshot() {
	if [[ -z "$E2E_BASE_STORE_DIR" ]]; then
		return 0
	fi

	# A store built on top of an existing tree carries that tree's earlier
	# runs (active WooPayments, orders, options), so it must never become
	# the snapshot. setup.sh records BASE_STORE_TREE_WAS_EMPTY before the
	# containers start.
	if [[ "$BASE_STORE_TREE_WAS_EMPTY" != true ]]; then
		warn "Not saving a base store snapshot: $BASE_STORE_WP_ROOT held an earlier store when setup started."
		return 0
	fi

	info "Saving base store snapshot to $E2E_BASE_STORE_DIR..."
	local tmp_dir="${E2E_BASE_STORE_DIR}.tmp"
	local wp_version

	# A snapshot is only a speed-up: a failed save warns and setup carries on.
	# The caller runs this under `||`, where `set -e` does not apply, so every
	# step is checked, and the snapshot is only moved into place when complete.
	if ! rm -rf "$tmp_dir" || ! mkdir -p "$tmp_dir" \
		|| ! wordpress_cli wp db export - --skip_ssl > "$tmp_dir/db.sql" \
		|| ! base_store_privileged tar --numeric-owner -czf "$tmp_dir/files.tar.gz" \
			-C "$BASE_STORE_WP_ROOT" \
			--exclude='./wp-content/plugins/woocommerce-payments' \
			--exclude="./wp-content/plugins/${DEV_TOOLS_DIR}" \
			--exclude='./wp-content/plugins/woocommerce-subscriptions' \
			--exclude='./wp-content/debug.log' \
			. \
		|| ! base_store_privileged chown "$(id -u):$(id -g)" "$tmp_dir/files.tar.gz" \
		|| ! wp_version=$(cli_debug wp core version) \
		|| [[ -z "$wp_version" || -z "$INSTALLED_WC_VERSION" ]]; then
		rm -rf "$tmp_dir"
		return 1
	fi

	printf 'wp=%s\nwc=%s\nphp=%s\n' "$wp_version" "$INSTALLED_WC_VERSION" "${E2E_PHP_VERSION:-8.4}" > "$tmp_dir/manifest"

	rm -rf "$E2E_BASE_STORE_DIR"
	mv "$tmp_dir" "$E2E_BASE_STORE_DIR"
	success "Base store snapshot saved ($(du -sh "$E2E_BASE_STORE_DIR" | cut -f1))"
}
