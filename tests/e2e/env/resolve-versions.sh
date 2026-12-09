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
	# The snapshot is only a speed-up: give up quickly rather than hold the job.
	curl --globoff --silent --show-error --fail --retry 2 --retry-all-errors --connect-timeout 5 --max-time 10 "$url" 2> /dev/null | jq -r "$field // empty" 2> /dev/null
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
# Without the fields turned off, the response carries every past release (about 115 KB instead of 1 KB).
echo "wc=$(resolve "${E2E_WC_VERSION:-latest}" 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=woocommerce&request[fields][versions]=0&request[fields][sections]=0&request[fields][reviews]=0&request[fields][description]=0&request[fields][screenshots]=0&request[fields][banners]=0&request[fields][contributors]=0' '.version')"
