<?php
/**
 * Class WC_Payments_Subscription_Migration_Log_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Constants;

// PHPUnit uses this file as the bootstrap for the two isolated filesystem cases.
if ( ! class_exists( WCPAY_UnitTestCase::class, false ) ) {
	$fixture_directory = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' );
	if ( false === $fixture_directory || ! is_file( $fixture_directory . 'wp-tests-config.php' ) ) {
		throw new RuntimeException( 'The migration log test requires a private WordPress test configuration.' );
	}

	define( 'WCPAY_MIGRATION_LOG_TEST_CHILD', true );
	define( 'WP_TESTS_CONFIG_FILE_PATH', $fixture_directory . 'wp-tests-config.php' );
	// Install into the child prefix even if the parent reused its own tables.
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	putenv( 'WP_TESTS_SKIP_INSTALL' );
	// The plugin test bootstrap supplies a default UPLOADS before loading the WP test config.
	require_once WP_TESTS_CONFIG_FILE_PATH;
	$test_library = getenv( 'WP_TESTS_DIR' );
	if ( ! $test_library ) {
		$test_library = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
	}
	require_once $test_library . '/includes/functions.php';
	// A new prefix does not have WooCommerce's tables when init starts.
	tests_add_filter( 'init', [ WC_Install::class, 'check_version' ], -1 );
	require dirname( __DIR__ ) . '/bootstrap.php';
}

/**
 * WC_Payments_Subscription_Migration_Log_Handler_Test unit tests.
 */
class WC_Payments_Subscription_Migration_Log_Handler_Test extends WCPAY_UnitTestCase {

	/**
	 * Parent process fixture containing the log directory and the incoming bootstrap settings.
	 *
	 * @var array{string, string, string, string|false}|null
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

		$id        = bin2hex( random_bytes( 12 ) );
		$directory = ABSPATH . 'wcpay-migration-' . $id;
		$prefix    = 'wpm_' . substr( $id, 0, 12 ) . '_';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! mkdir( $directory, 0700 ) ) {
			throw new RuntimeException( 'Could not create a private migration log directory.' );
		}

		try {
			self::write_child_configuration( $directory, $prefix );
		} catch ( Throwable $error ) {
			self::remove_private_directory( $directory );
			throw $error;
		}

		self::$log_fixture = [ $directory, $prefix, $GLOBALS['__PHPUNIT_BOOTSTRAP'], getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) ];

		$GLOBALS['__PHPUNIT_BOOTSTRAP'] = __FILE__;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		putenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY=' . trailingslashit( $directory ) );
	}

	/**
	 * Give the child its own WordPress tables, uploads, and log directory.
	 *
	 * @param string $directory Private fixture directory.
	 * @param string $prefix Private table prefix.
	 * @throws RuntimeException If the configuration cannot be written.
	 */
	private static function write_child_configuration( string $directory, string $prefix ): void {
		global $wpdb;

		// Core expects registered themes and a writable upload directory during install.
		if ( ! wp_mkdir_p( $directory . '/content/themes' ) || ! wp_mkdir_p( $directory . '/content/uploads' ) ) {
			throw new RuntimeException( 'Could not create the isolated WordPress content directories.' );
		}

		$constants = [
			'ABSPATH'                => ABSPATH,
			'DB_NAME'                => DB_NAME,
			'DB_USER'                => DB_USER,
			'DB_PASSWORD'            => DB_PASSWORD,
			'DB_HOST'                => DB_HOST,
			'DB_CHARSET'             => $wpdb->charset,
			'DB_COLLATE'             => $wpdb->collate,
			'WP_TESTS_DOMAIN'        => WP_TESTS_DOMAIN,
			'WP_TESTS_EMAIL'         => WP_TESTS_EMAIL,
			'WP_TESTS_TITLE'         => WP_TESTS_TITLE,
			'WP_PHP_BINARY'          => defined( 'WP_PHP_BINARY' ) ? constant( 'WP_PHP_BINARY' ) : PHP_BINARY,
			'WP_DEBUG'               => WP_DEBUG,
			'WP_CONTENT_DIR'         => $directory . '/content',
			'WP_PLUGIN_DIR'          => WP_PLUGIN_DIR,
			'UPLOADS'                => basename( $directory ) . '/content/uploads',
			'WC_LOG_DIR'             => $directory . '/logs/',
			'WP_HTTP_BLOCK_EXTERNAL' => true,
		];

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote values for the private PHP test configuration.
		$configuration = '<?php' . PHP_EOL . '$table_prefix = ' . var_export( $prefix, true ) . ';' . PHP_EOL;
		foreach ( $constants as $name => $value ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Quote values for the private PHP test configuration.
			$configuration .= 'define( ' . var_export( $name, true ) . ', ' . var_export( $value, true ) . ' );' . PHP_EOL;
		}

		// This config contains the test connection details and stays inside the 0700 directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $directory . '/wp-tests-config.php', $configuration ) ) {
			throw new RuntimeException( 'Could not write the isolated WordPress test configuration.' );
		}
	}

	/**
	 * Release only this fixture's files and database tables and restore the parent bootstrap.
	 */
	public static function tearDownAfterClass(): void {
		try {
			if ( defined( 'WCPAY_MIGRATION_LOG_TEST_CHILD' ) ) {
				self::remove_private_directory( self::log_directory() );
			} elseif ( null !== self::$log_fixture ) {
				[ $directory, $prefix, $bootstrap, $previous_directory ] = self::$log_fixture;
				self::$log_fixture                                       = null;
				$GLOBALS['__PHPUNIT_BOOTSTRAP']                          = $bootstrap;
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
				putenv( false === $previous_directory ? 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' : 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY=' . $previous_directory );

				try {
					self::drop_private_tables( $prefix );
				} finally {
					self::remove_private_directory( $directory );
				}
			}
		} finally {
			parent::tearDownAfterClass();
		}
	}

	/**
	 * Remove tables under the randomly allocated child prefix.
	 *
	 * @param string $prefix Private table prefix.
	 */
	private static function drop_private_tables( string $prefix ): void {
		// DROP TABLE commits implicitly, so use a connection separate from the parent test transaction.
		$database = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$tables   = $database->get_col( $database->prepare( 'SHOW TABLES LIKE %s', $database->esc_like( $prefix ) . '%' ) );
		foreach ( $tables as $table ) {
			if ( 0 === strpos( $table, $prefix ) && preg_match( '/^[a-zA-Z0-9_]+$/D', $table ) ) {
				// The identifier belongs to this fixture and contains only word characters.
				$database->query( "DROP TABLE `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}

	/**
	 * Remove files that belong to the test-owned directory.
	 *
	 * @param string $directory Path of the test-owned directory.
	 */
	private static function remove_private_directory( string $directory ): void {
		if ( ! is_dir( $directory ) ) {
			return;
		}

		$entries = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $entries as $entry ) {
			if ( ! $entry->isLink() && $entry->isDir() ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				rmdir( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $directory );
	}

	/**
	 * Path to the child process's log directory.
	 *
	 * @return string
	 */
	private static function log_directory(): string {
		return getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ) . 'logs/';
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

		wp_mkdir_p( self::log_directory() );
		$logger->log( 'Test migration record' );

		$written = $this->get_migration_file_names();
		$this->assertCount( 1, $written );
		$written_path = self::log_directory() . $written[0];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$written_contents = file_get_contents( $written_path );
		$this->assertStringContainsString( 'DEBUG Test migration record', $written_contents );

		$hash     = wp_hash( $source );
		$old_path = self::log_directory() . "$source-2000-01-01-$hash.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$this->assertTrue( rename( $written_path, $old_path ) );
		$recent_date   = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$neighbor_path = self::log_directory() . "other-woocommerce-source-$recent_date-neighbor.log";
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

		wp_mkdir_p( self::log_directory() );
		$source   = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$hash     = wp_hash( $source );
		$old_path = self::log_directory() . "$source-2000-01-01-$hash.log";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $old_path, "Prior migration record one\nPrior migration record two\n" );

		$before   = gmdate( 'Y-m-d' );
		$new_path = self::log_directory() . "$source-$before-$hash.log";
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
		return file_get_contents( self::log_directory() . $files[0] );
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
		$this->assertMatchesRegularExpression( '/^[a-zA-Z0-9_]+$/D', $wpdb->prefix );
		$created = $wpdb->query(
			// The validated identifier works on WordPress versions before the %i placeholder.
			"CREATE TEMPORARY TABLE `{$wpdb->prefix}woocommerce_log` (
				log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				timestamp DATETIME NOT NULL,
				level SMALLINT NOT NULL,
				source VARCHAR(200) NOT NULL,
				message LONGTEXT NOT NULL,
				context LONGTEXT DEFAULT NULL
			) ENGINE=InnoDB"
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
					"UPDATE `{$wpdb->prefix}woocommerce_log` SET timestamp = %s WHERE message IN ( %s, %s )",
					$old_timestamp,
					'Retained migration record',
					'Expired WooCommerce record'
				)
			);

			$before = $wpdb->get_results( "SELECT log_id, level, source, message, timestamp, context FROM `{$wpdb->prefix}woocommerce_log` ORDER BY log_id", ARRAY_A );
			$this->assertSame( [ 'Retained migration record', 'Expired WooCommerce record', 'Current WooCommerce record' ], array_column( $before, 'message' ) );
			$this->assertSame( [ 'woopayments-subscription-migration', 'other-woocommerce-source', 'other-woocommerce-source' ], array_column( $before, 'source' ) );
			$this->assertSame( $old_timestamp, $before[0]['timestamp'] );
			$this->assertSame( $old_timestamp, $before[1]['timestamp'] );

			/** This action is documented in WooCommerce. */
			do_action( 'woocommerce_cleanup_logs' );

			$after = $wpdb->get_results( "SELECT log_id, level, source, message, timestamp, context FROM `{$wpdb->prefix}woocommerce_log` ORDER BY log_id", ARRAY_A );
			$this->assertCount( 2, $after );
			$retained_fields = array_flip( [ 'log_id', 'level', 'source', 'message', 'timestamp' ] );
			$this->assertSame( array_intersect_key( $before[0], $retained_fields ), array_intersect_key( $after[0], $retained_fields ) );
			$this->assertSame( $before[2], $after[1] );
		} finally {
			$wpdb->query( "DROP TEMPORARY TABLE `{$wpdb->prefix}woocommerce_log`" );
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
