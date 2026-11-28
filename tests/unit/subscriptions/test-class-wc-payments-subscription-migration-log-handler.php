<?php
/**
 * Class WC_Payments_Subscription_Migration_Log_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Constants;

// PHPUnit uses this file as the bootstrap for the two isolated filesystem cases.
if ( ! class_exists( WCPAY_UnitTestCase::class, false ) ) {
	$log_directory = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' );
	if ( false === $log_directory || ! is_dir( $log_directory ) ) {
		throw new RuntimeException( 'The migration log test requires a private log directory.' );
	}

	define( 'WCPAY_MIGRATION_LOG_TEST_CHILD', true );
	define( 'WC_LOG_DIR', $log_directory );
	// The parent already installed the WordPress test database.
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	putenv( 'WP_TESTS_SKIP_INSTALL=1' );
	require dirname( __DIR__ ) . '/bootstrap.php';
}

/**
 * WC_Payments_Subscription_Migration_Log_Handler_Test unit tests.
 */
class WC_Payments_Subscription_Migration_Log_Handler_Test extends WCPAY_UnitTestCase {

	/**
	 * Parent process fixture containing the log directory and the incoming bootstrap settings.
	 *
	 * @var array{string, string, string|false}|null
	 */
	private static $log_fixture;

	/**
	 * Use the real WooCommerce log directory constant in each isolated filesystem case.
	 *
	 * @throws RuntimeException If the private directory cannot be created.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( defined( 'WCPAY_MIGRATION_LOG_TEST_CHILD' ) ) {
			return;
		}

		$directory = trailingslashit( get_temp_dir() ) . 'wcpay-migration-' . bin2hex( random_bytes( 12 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! mkdir( $directory, 0700 ) ) {
			throw new RuntimeException( 'Could not create a private migration log directory.' );
		}

		self::$log_fixture              = [ $directory, $GLOBALS['__PHPUNIT_BOOTSTRAP'], getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) ];
		$GLOBALS['__PHPUNIT_BOOTSTRAP'] = __FILE__;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		putenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY=' . trailingslashit( $directory ) );
	}

	/**
	 * Release the private files after each child and restore the parent bootstrap.
	 */
	public static function tearDownAfterClass(): void {
		try {
			if ( defined( 'WCPAY_MIGRATION_LOG_TEST_CHILD' ) ) {
				self::empty_private_log_directory( getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) );
			} elseif ( null !== self::$log_fixture ) {
				[ $directory, $bootstrap, $previous_directory ] = self::$log_fixture;
				self::$log_fixture                              = null;
				$GLOBALS['__PHPUNIT_BOOTSTRAP']                 = $bootstrap;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
				putenv( false === $previous_directory ? 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' : 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY=' . $previous_directory );
				self::empty_private_log_directory( $directory );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $directory );
			}
		} finally {
			parent::tearDownAfterClass();
		}
	}

	/**
	 * Remove files that belong to the test-owned directory.
	 *
	 * @param string $directory Path of the test-owned directory.
	 */
	private static function empty_private_log_directory( string $directory ): void {
		foreach ( new FilesystemIterator( $directory ) as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			unlink( $entry->getPathname() );
		}
	}

	/**
	 * Test that the logger is called with the correct arguments.
	 */
	public function test_log() {
		$mock_logger = $this->getMockBuilder( 'WC_Logger' )
			->disableOriginalConstructor()
			->getMock();

		$mock_logger->expects( $this->once() )
			->method( 'debug' )
			->with( 'test message', [ 'source' => 'woopayments-subscription-migration' ] );

		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$this->set_logger_property( $logger, $mock_logger );

		$logger->log( 'test message' );
	}

	/**
	 * Tests that a migration log survives WooCommerce's day-based cleanup.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_extend_life_of_migration_file_logs() {
		$source = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$logger->init_hooks();

		$file_handler = new WC_Log_Handler_File();
		$this->set_logger_property( $logger, new WC_Logger( [ $file_handler ] ) );
		$logger->log( 'Test migration record' );

		$written = $this->get_migration_file_names();
		$this->assertCount( 1, $written );
		$written_path = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . $written[0];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$written_contents = file_get_contents( $written_path );
		$this->assertStringContainsString( 'DEBUG Test migration record', $written_contents );

		$hash     = wp_hash( $source );
		$old_path = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . "$source-2000-01-01-$hash.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$this->assertTrue( rename( $written_path, $old_path ) );
		$recent_date   = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$neighbor_path = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . "other-woocommerce-source-$recent_date-neighbor.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $neighbor_path, "Other WooCommerce record\n" );

		$before = gmdate( 'Y-m-d' );
		/** This action is documented in WooCommerce. */
		do_action( 'woocommerce_cleanup_logs' );
		$after = gmdate( 'Y-m-d' );

		$this->assertFileDoesNotExist( $old_path );
		$this->assertSame(
			$written_contents,
			$this->get_migrated_log_contents( $hash, $before, $after )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( "Other WooCommerce record\n", file_get_contents( $neighbor_path ) );
	}

	/**
	 * Tests that cleanup preserves the exact contents of a pre-existing migration log before the new record.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_extend_life_of_migration_file_logs_merges_files_in_chronological_order() {
		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$logger->init_hooks();

		$source   = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$hash     = wp_hash( $source );
		$old_path = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . "$source-2000-01-01-$hash.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $old_path, "Prior migration record one\nPrior migration record two\n" );

		$before   = gmdate( 'Y-m-d' );
		$new_path = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . "$source-$before-$hash.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $new_path, "New migration record\n" );

		/** This action is documented in WooCommerce. */
		do_action( 'woocommerce_cleanup_logs' );
		$after = gmdate( 'Y-m-d' );

		$this->assertFileDoesNotExist( $old_path );
		$this->assertSame(
			"Prior migration record one\nPrior migration record two\nNew migration record\n",
			$this->get_migrated_log_contents( $hash, $before, $after )
		);
	}

	/**
	 * Reads the retained migration file, allowing the date of either end of cleanup.
	 *
	 * @param string $hash File hash.
	 * @param string $before UTC date before cleanup.
	 * @param string $after UTC date after cleanup.
	 * @return string|false
	 */
	private function get_migrated_log_contents( string $hash, string $before, string $after ) {
		$source = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$files  = $this->get_migration_file_names();
		$this->assertCount( 1, $files );
		$this->assertContains( $files[0], [ "$source-$before-$hash.log", "$source-$after-$hash.log" ] );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return file_get_contents( getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . $files[0] );
	}

	/**
	 * Lists the migration files in this case's private log directory.
	 *
	 * @return string[]
	 */
	private function get_migration_file_names(): array {
		$source = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		return array_values(
			array_filter(
				WC_Log_Handler_File::get_log_files(),
				static function ( $file_name ) use ( $source ) {
					return 0 === strpos( $file_name, $source . '-' );
				}
			)
		);
	}

	/**
	 * Tests that DB cleanup deletes an expired non-migration log and restores the retained log's timestamp.
	 */
	public function test_extend_life_of_migration_db_logs() {
		global $wpdb, $wp_filter;

		// Both cleanup handlers use this table name. The temporary table shadows stored logs only for this connection.
		$table   = $wpdb->prefix . 'woocommerce_log';
		$created = $wpdb->query(
			$wpdb->prepare(
				'CREATE TEMPORARY TABLE %i (
					log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
					timestamp DATETIME NOT NULL,
					level SMALLINT NOT NULL,
					source VARCHAR(200) NOT NULL,
					message LONGTEXT NOT NULL,
					context LONGTEXT DEFAULT NULL
				) ENGINE=InnoDB',
				$table
			)
		);
		$this->assertNotFalse( $created );

		$hook          = 'woocommerce_cleanup_logs';
		$previous_hook = $wp_filter[ $hook ] ?? null;
		unset( $wp_filter[ $hook ] );

		try {
			$db_logger = new WC_Logger( [ new WC_Log_Handler_DB() ] );
			$logger    = new WC_Payments_Subscription_Migration_Log_Handler();
			$this->set_logger_property( $logger, $db_logger );

			// Restore the exact previous override, including the absence of an override.
			$constants = new ReflectionProperty( Constants::class, 'set_constants' );
			$constants->setAccessible( true );
			$previous_constants = $constants->getValue();
			Constants::set_constant( 'WC_LOG_HANDLER', WC_Log_Handler_DB::class );
			try {
				$logger->init_hooks();
			} finally {
				$constants->setValue( null, $previous_constants );
			}

			add_action( $hook, [ $db_logger, 'clear_expired_logs' ] );
			$logger->log( 'Retained migration record' );
			$db_logger->debug( 'Expired WooCommerce record', [ 'source' => 'other-woocommerce-source' ] );
			$db_logger->debug( 'Current WooCommerce record', [ 'source' => 'other-woocommerce-source' ] );

			$old_timestamp = gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS );
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET timestamp = %s WHERE message IN ( %s, %s )',
					$table,
					$old_timestamp,
					'Retained migration record',
					'Expired WooCommerce record'
				)
			);

			$before = $wpdb->get_results( $wpdb->prepare( 'SELECT source, message, timestamp, context FROM %i ORDER BY log_id', $table ), ARRAY_A );
			$this->assertSame( [ 'Retained migration record', 'Expired WooCommerce record', 'Current WooCommerce record' ], array_column( $before, 'message' ) );
			$this->assertSame( [ 'woopayments-subscription-migration', 'other-woocommerce-source', 'other-woocommerce-source' ], array_column( $before, 'source' ) );
			$this->assertSame( $old_timestamp, $before[0]['timestamp'] );
			$this->assertSame( $old_timestamp, $before[1]['timestamp'] );

			/** This action is documented in WooCommerce. */
			do_action( 'woocommerce_cleanup_logs' );

			$after = $wpdb->get_results( $wpdb->prepare( 'SELECT source, message, timestamp, context FROM %i ORDER BY log_id', $table ), ARRAY_A );
			$this->assertSame( [ $before[0], $before[2] ], $after );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE %i', $table ) );
			if ( null === $previous_hook ) {
				unset( $wp_filter[ $hook ] );
			} else {
				$wp_filter[ $hook ] = $previous_hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/**
	 * Sets the private logger on a migration log handler.
	 *
	 * @param WC_Payments_Subscription_Migration_Log_Handler $logger Migration log handler.
	 * @param WC_Logger                                       $wc_logger WooCommerce logger.
	 */
	private function set_logger_property( $logger, $wc_logger ) {
		$property = new ReflectionProperty( $logger, 'logger' );
		$property->setAccessible( true );
		$property->setValue( $logger, $wc_logger );
	}
}
