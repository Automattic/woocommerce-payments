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

# --user 33:33 forces the wordpress:cli container to use a user with the same ID as the main wordpress container. See:
# https://hub.docker.com/_/wordpress#running-as-an-arbitrary-user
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
	docker run -i --rm --user 33:33 --env-file ${E2E_ROOT}/env/default.env --volumes-from "$CLIENT_CONTAINER" --network container:"$CLIENT_CONTAINER" wordpress:cli "$@"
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
