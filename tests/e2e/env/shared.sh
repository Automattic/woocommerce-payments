#!/usr/bin/env bash

# Init variables and functions used in other scripts
cwd=$(pwd)
export WCP_ROOT=$cwd
export E2E_ROOT="$cwd/tests/e2e"
export WP_URL="localhost:8084"
export SERVER_PATH="$E2E_ROOT/deps/transact-platform-server-e2e"
export SERVER_CONTAINER="transact_platform_server_wordpress_e2e"
export DEV_TOOLS_DIR="wcp-dev-tools-e2e"
export DEV_TOOLS_PATH="$E2E_ROOT/deps/$DEV_TOOLS_DIR"
export CLIENT_CONTAINER="wcp_e2e_wordpress"
export USERS_CONFIG_JSON_PATH="$E2E_ROOT/config/users.json"

step() {
	echo
	echo "===> $1"
}

redirect_output() {
	if [[ "$DEBUG" = true ]]; then
        "$@"
    else
        "$@" > /dev/null
    fi
}

# Runs inside the already-running WordPress container, which ships WP-CLI (see
# wordpress-xdebug/Dockerfile), the MariaDB client and the DB credentials from
# default.env. Setup makes ~60 WP-CLI calls; starting a fresh wordpress:cli
# container for each one cost a container start plus a cold PHP boot every time.
# --user 33:33 runs as www-data, the owner of the WordPress files.
#
# WP-CLI 3 runs `wp` with PHP's 128M memory_limit, which loading WooCommerce and WooPayments exceeds,
# and in the admin context, where WooCommerce's first-activation redirect exits the next command with
# status 0 before it runs. Run `wp` the way WP-CLI 2 did: without a memory limit and in the cli context.
wordpress_cli()
{
	if [[ "$1" = wp ]]; then
		shift
		set -- php -d memory_limit=-1 /usr/local/bin/wp --context=cli "$@"
	fi
	# WORDPRESS_CONFIG_EXTRA is for web requests: it derives WP_SITEURL/WP_HOME from the
	# request's host. WP-CLI has no host, so it would get http://localhost, without the
	# port, in URLs and GUIDs it writes. Clear it, as the separate wordpress:cli container did.
	docker exec -i --user 33:33 -e WORDPRESS_CONFIG_EXTRA= "$CLIENT_CONTAINER" "$@"
}

cli()
{
	redirect_output wordpress_cli "$@"
}

# Function to log WP-CLI output without redirecting the output to /dev/null.
# Works even when the DEBUG flag is unset or set to false
cli_debug()
{
	wordpress_cli "$@"
}

# version_gte <version> <minimum>: true when version >= minimum. Compares on the
# host with `sort -V`, so it costs no WordPress boot.
version_gte()
{
	[[ "$(printf '%s\n' "$2" "$1" | sort -V | head -1)" == "$2" ]]
}

# Every `wp` call boots WordPress and its plugins, about half a second each.
# wp_batch queues a command (the arguments you would pass to `wp`); wp_batch_run
# runs the queue in one WP-CLI process through wp-cli-batch.php, in order,
# stopping at the first failure. Activate plugins before wp_batch_run: their
# own commands exist only in a process that loaded them.
WP_BATCH=()

wp_batch()
{
	WP_BATCH+=("$(jq -cn '$ARGS.positional' --args -- "$@")")
}

wp_batch_run()
{
	if [[ ${#WP_BATCH[@]} -eq 0 ]]; then
		return 0
	fi
	printf '%s\n' "${WP_BATCH[@]}" | cli wp eval-file wp-content/plugins/woocommerce-payments/tests/e2e/env/wp-cli-batch.php
	WP_BATCH=()
}
