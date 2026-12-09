<?php
/**
 * Runs several WP-CLI commands in one WP-CLI process, so E2E setup boots
 * WordPress once instead of once per command (about half a second each).
 *
 * Reads one command per line from STDIN: a JSON array of the arguments you
 * would pass to `wp`, for example ["option","set","blogname","Shop"].
 * `--key=value` and `--flag` become associative arguments. `--user=<login>`
 * sets the current user for that command, as WP-CLI's global flag does.
 * A failing command (WP_CLI::error) ends the process with an error naming it;
 * a command that ends the process early does too, so no command is skipped
 * silently.
 *
 * Plugins must already be active: a plugin's own commands exist only in a
 * process that loaded it. Commands that WP-CLI prepares before loading
 * WordPress cannot run here either, and the runner refuses them: for example,
 * `wp import` gets WP_LOAD_IMPORTERS and WP_IMPORTING only when it is the
 * command the process started with (WP_CLI\Runner, cmd_starts_with).
 *
 * Usage: wp eval-file <this file> < commands.jsonl (see wp_batch in shared.sh).
 *
 * @package WooCommerce\Payments\Tests\E2E
 */

$wcpay_e2e_batch_current = null;

register_shutdown_function(
	function () use ( &$wcpay_e2e_batch_current ) {
		if ( null !== $wcpay_e2e_batch_current ) {
			fwrite( STDERR, 'WP-CLI batch stopped while running: wp ' . $wcpay_e2e_batch_current . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			exit( 1 );
		}
	}
);

// Commands WP_CLI\Runner (WP-CLI 3.0) sets up before loading WordPress.
$wcpay_e2e_batch_own_process = [ 'import', 'help', 'core', 'config create', 'cron event run', 'cache flush', 'search-replace' ];

$wcpay_e2e_batch_lines = file( 'php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

foreach ( (array) $wcpay_e2e_batch_lines as $wcpay_e2e_batch_line ) {
	$wcpay_e2e_batch_argv = json_decode( $wcpay_e2e_batch_line, true );
	if ( ! is_array( $wcpay_e2e_batch_argv ) || [] === $wcpay_e2e_batch_argv ) {
		WP_CLI::error( 'Not a JSON array of WP-CLI arguments: ' . $wcpay_e2e_batch_line );
	}

	foreach ( $wcpay_e2e_batch_own_process as $wcpay_e2e_batch_prefix ) {
		$wcpay_e2e_batch_prefix_args = explode( ' ', $wcpay_e2e_batch_prefix );
		if ( array_slice( $wcpay_e2e_batch_argv, 0, count( $wcpay_e2e_batch_prefix_args ) ) === $wcpay_e2e_batch_prefix_args ) {
			WP_CLI::error( "`wp $wcpay_e2e_batch_prefix` must run in its own WP-CLI process: WP-CLI sets it up before loading WordPress." );
		}
	}

	$wcpay_e2e_batch_positional = [];
	$wcpay_e2e_batch_assoc      = [];
	foreach ( $wcpay_e2e_batch_argv as $wcpay_e2e_batch_arg ) {
		if ( 0 === strpos( $wcpay_e2e_batch_arg, '--' ) ) {
			$wcpay_e2e_batch_pair                              = explode( '=', substr( $wcpay_e2e_batch_arg, 2 ), 2 );
			$wcpay_e2e_batch_assoc[ $wcpay_e2e_batch_pair[0] ] = $wcpay_e2e_batch_pair[1] ?? true;
		} else {
			$wcpay_e2e_batch_positional[] = $wcpay_e2e_batch_arg;
		}
	}

	// Name the command in logs and errors without its token values.
	$wcpay_e2e_batch_current = implode( ' ', preg_replace( '/^(--[a-z_]*token)=.*/', '$1=***', $wcpay_e2e_batch_argv ) );
	WP_CLI::log( 'wp ' . $wcpay_e2e_batch_current );

	$wcpay_e2e_batch_previous_user = get_current_user_id();
	if ( isset( $wcpay_e2e_batch_assoc['user'] ) ) {
		$wcpay_e2e_batch_user = get_user_by( 'login', $wcpay_e2e_batch_assoc['user'] );
		if ( ! $wcpay_e2e_batch_user ) {
			WP_CLI::error( 'No user with the login ' . $wcpay_e2e_batch_assoc['user'] );
		}
		wp_set_current_user( $wcpay_e2e_batch_user->ID );
		unset( $wcpay_e2e_batch_assoc['user'] );
	}

	WP_CLI::run_command( $wcpay_e2e_batch_positional, $wcpay_e2e_batch_assoc );

	wp_set_current_user( $wcpay_e2e_batch_previous_user );
	$wcpay_e2e_batch_current = null;
}
