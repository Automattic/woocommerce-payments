<?php
/**
 * Runs several WP-CLI commands in one WP-CLI process, so E2E setup boots
 * WordPress once instead of once per command (about half a second each).
 *
 * Reads one command per line from STDIN: a JSON array of the arguments you
 * would pass to `wp`, for example ["option","set","blogname","Shop"].
 * Arguments are parsed as WP-CLI parses its own command line. `--user=<login>`
 * sets the current user for that command, as WP-CLI's global flag does; any
 * other global flag is refused, since the process has already started.
 * A failing command (WP_CLI::error) ends the process with an error naming it;
 * a command that ends the process early does too, so no command is skipped
 * silently. `wp post`, `wp user` and `wp comment` `update` and `delete` always
 * do: they call exit() after reporting success (CommandWithDBObject), so they
 * cannot be batched.
 *
 * Plugins must already be active: a plugin's own commands exist only in a
 * process that loaded it. Commands that WP-CLI prepares before loading
 * WordPress cannot run here either, and the runner refuses them: for example,
 * `wp import` gets WP_LOAD_IMPORTERS and WP_IMPORTING only when it is the
 * command the process started with (WP_CLI\Runner, cmd_starts_with).
 *
 * Usage: wp eval-file <this file> < commands.jsonl (see wp_batch in shared.sh).
 * eval-file includes this file inside a method, so its variables are local.
 *
 * @package WooCommerce\Payments\Tests\E2E
 */

$current = null;

register_shutdown_function(
	function () use ( &$current ) {
		if ( null !== $current ) {
			fwrite( STDERR, 'WP-CLI batch stopped while running: wp ' . $current . PHP_EOL );
			exit( 1 );
		}
	}
);

// Commands WP_CLI\Runner (WP-CLI 3.0) sets up before loading WordPress.
$own_process = [ 'import', 'help', 'core', 'config create', 'cron event run', 'cache flush', 'search-replace' ];

$lines = file( 'php://stdin', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

foreach ( (array) $lines as $line ) {
	$command = json_decode( $line, true );
	if ( ! is_array( $command ) || [] === $command ) {
		WP_CLI::error( 'Not a JSON array of WP-CLI arguments: ' . $line );
	}

	foreach ( $own_process as $prefix ) {
		$prefix_args = explode( ' ', $prefix );
		if ( array_slice( $command, 0, count( $prefix_args ) ) === $prefix_args ) {
			WP_CLI::error( "`wp $prefix` must run in its own WP-CLI process: WP-CLI sets it up before loading WordPress." );
		}
	}

	list( $positional, $assoc, $runtime ) = WP_CLI::get_configurator()->parse_args( $command );

	// Name the command in logs and errors without its token values.
	$current = implode( ' ', preg_replace( '/^(--[a-z_]*token)=.*/', '$1=***', $command ) );
	WP_CLI::log( 'wp ' . $current );

	$unsupported = array_diff( array_keys( $runtime ), [ 'user' ] );
	if ( $unsupported ) {
		WP_CLI::error( 'Global flags other than --user cannot change mid-batch: --' . implode( ', --', $unsupported ) );
	}

	$previous_user = get_current_user_id();
	if ( isset( $runtime['user'] ) ) {
		$user = get_user_by( 'login', $runtime['user'] );
		if ( ! $user ) {
			WP_CLI::error( 'No user with the login ' . $runtime['user'] );
		}
		wp_set_current_user( $user->ID );
	}

	WP_CLI::run_command( $positional, $assoc );

	wp_set_current_user( $previous_user );
	$current = null;
}
