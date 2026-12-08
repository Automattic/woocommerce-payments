<?php
/**
 * Class WC_Payments_Subscription_Migration_File_Log_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Subscription_Migration_File_Log_Handler_Test unit tests.
 */
class WC_Payments_Subscription_Migration_File_Log_Handler_Test extends WCPAY_UnitTestCase {

	/**
	 * Caller-owned migration logs parked outside the logger's *.log selection.
	 *
	 * @var array<string,string>
	 */
	private $saved_logs = [];

	/**
	 * Paths created or renamed by this case.
	 *
	 * @var string[]
	 */
	private $fixture_logs = [];

	/**
	 * Start with an empty migration log set while preserving the original files.
	 */
	private function move_existing_logs_aside(): void {
		foreach ( $this->get_log_files() as $path ) {
			$backup = dirname( $path ) . '/.wcpay-' . wp_generate_uuid4() . '.bak';
			rename( $path, $backup );
			$this->saved_logs[ $path ] = $backup;
		}
	}

	public function tear_down() {
		try {
			foreach ( array_unique( $this->fixture_logs ) as $path ) {
				if ( file_exists( $path ) ) {
					unlink( $path );
				}
			}
		} finally {
			foreach ( $this->saved_logs as $path => $backup ) {
				rename( $backup, $path );
			}
			parent::tear_down();
		}
	}

	/**
	 * Tests that migration log files are renamed to today's date when the cleanup action runs.
	 *
	 * This ensures our migration files won't be deleted by WC's date-based log cleanup.
	 */
	public function test_extend_life_of_migration_file_logs() {
		$this->move_existing_logs_aside();
		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$logger->init_hooks();

		$log_dir  = trailingslashit( WC_LOG_DIR );
		$handle   = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$old_date = gmdate( 'Y-m-d', time() - YEAR_IN_SECONDS );
		$old_path = $log_dir . $handle . '-' . $old_date . '-' . wp_hash( $handle ) . '.log';
		$new_path = str_replace( $old_date, gmdate( 'Y-m-d' ), $old_path );

		// Seed the aged file directly. A shared logger may still hold the caller's open file descriptor.
		$this->fixture_logs = [ $old_path, $new_path ];
		wp_mkdir_p( $log_dir );
		file_put_contents( $old_path, "Migration message\n" );

		// Let the real cleanup handlers rotate the fixture before WooCommerce expires old logs.
		do_action( 'woocommerce_cleanup_logs' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle

		$this->assertFileDoesNotExist( $old_path );
		$this->assertFileExists( $new_path );
		$this->assertSame( "Migration message\n", file_get_contents( $new_path ) );
	}

	/**
	 * Tests that when merging log files, chronological order is preserved (old logs first, then new logs).
	 *
	 * This ensures memory-efficient stream-based merging maintains proper log order.
	 */
	public function test_extend_life_of_migration_file_logs_merges_files_in_chronological_order() {
		$this->move_existing_logs_aside();
		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$logger->init_hooks();

		$log_dir            = trailingslashit( WC_LOG_DIR );
		$old_message        = 'Old message from yesterday';
		$new_message        = 'New message from today';
		$today              = gmdate( 'Y-m-d' );
		$old_date           = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$hash               = wp_hash( WC_Payments_Subscription_Migration_Log_Handler::HANDLE );
		$old_file_name      = WC_Payments_Subscription_Migration_Log_Handler::HANDLE . "-{$old_date}-{$hash}.log";
		$new_file_name      = WC_Payments_Subscription_Migration_Log_Handler::HANDLE . "-{$today}-{$hash}.log";
		$old_file_path      = $log_dir . $old_file_name;
		$new_file_path      = $log_dir . $new_file_name;
		$this->fixture_logs = [ $old_file_path, $new_file_path ];

		// The test writes into WC_LOG_DIR directly, so it must not rely on another test having created it.
		wp_mkdir_p( $log_dir );

		// Create an "old" log file with old date in filename.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $old_file_path, $old_message . "\n" );

		// Create a "new" log file with today's date in filename.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $new_file_path, $new_message . "\n" );

		// Verify both files exist before cleanup.
		$this->assertFileExists( $old_file_path, 'Old log file should exist before cleanup.' );
		$this->assertFileExists( $new_file_path, 'New log file should exist before cleanup.' );

		// Trigger WC's log cleanup - our handler merges and renames files.
		do_action( 'woocommerce_cleanup_logs' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle

		// Old file should be gone (merged into new file).
		$this->assertFileDoesNotExist( $old_file_path, 'Old log file should be deleted after merge.' );

		// New file should exist with merged content.
		$this->assertFileExists( $new_file_path, 'New log file should exist after merge.' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$merged_content = file_get_contents( $new_file_path );

		// Verify both messages are present.
		$this->assertStringContainsString( $old_message, $merged_content, 'Old message should be in merged file.' );
		$this->assertStringContainsString( $new_message, $merged_content, 'New message should be in merged file.' );

		// Verify chronological order: old message should appear before new message.
		$old_position = strpos( $merged_content, $old_message );
		$new_position = strpos( $merged_content, $new_message );
		$this->assertLessThan( $new_position, $old_position, 'Old logs should appear before new logs in merged file.' );
	}

	/**
	 * Get all logs files associated with our log handler or these tests.
	 */
	private function get_log_files() {
		$logs = [];

		foreach ( WC_Log_Handler_File::get_log_files() as $log_file_name ) {
			if ( strpos( $log_file_name, WC_Payments_Subscription_Migration_Log_Handler::HANDLE ) === 0 ) {
				$logs[] = trailingslashit( WC_LOG_DIR ) . $log_file_name;
			}
		}

		return $logs;
	}
}
