#!/usr/bin/env bash

# Prints the WordPress and WooCommerce versions an E2E setup will install, as
# `wp=<version>` and `wc=<version>` lines, for the base store snapshot's cache
# key (see base-store.sh). `latest` is resolved through the WordPress.org APIs.
# A version that cannot be pinned down (for example `nightly`) or a failed
# lookup prints an empty value, which tells CI not to use the snapshot.

is_version() {
	[[ "$1" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?(-[0-9A-Za-z.]+)?$ ]]
}

fetch_json_field() {
	local url=$1
	local field=$2
	curl --globoff --silent --show-error --fail --retry 3 --retry-all-errors --max-time 20 "$url" 2> /dev/null | jq -r "$field // empty" 2> /dev/null
}

resolve() {
	local requested=$1
	local latest_url=$2
	local latest_field=$3
	local version=""

	if [[ -z "$requested" || "$requested" == "latest" ]]; then
		version=$(fetch_json_field "$latest_url" "$latest_field")
	else
		version=$requested
	fi

	if is_version "$version"; then
		echo "$version"
	fi
}

echo "wp=$(resolve "${E2E_WP_VERSION:-latest}" 'https://api.wordpress.org/core/version-check/1.7/' '.offers[0].version')"
echo "wc=$(resolve "${E2E_WC_VERSION:-latest}" 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=woocommerce' '.version')"
