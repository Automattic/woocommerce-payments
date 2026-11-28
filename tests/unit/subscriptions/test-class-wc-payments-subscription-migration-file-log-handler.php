<?php
/**
 * Class WC_Payments_Subscription_Migration_File_Log_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

// PHPUnit uses this file as a bootstrap only for the isolated filesystem cases.
if ( ! class_exists( WCPAY_UnitTestCase::class, false ) ) {
	$fixture_directory = getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' );
	$fixture_root      = is_string( $fixture_directory ) ? realpath( $fixture_directory ) : false;
	$config            = false === $fixture_root ? '' : $fixture_root . '/wp-tests-config.php';
	if ( false === $fixture_root
		|| 1 !== preg_match( '/^wcpay-migration-([a-f0-9]{24})$/D', basename( $fixture_root ), $fixture_id )
		|| realpath( $config ) !== $config
		|| defined( 'WP_TESTS_CONFIG_FILE_PATH' )
		|| defined( 'ABSPATH' ) || defined( 'WP_CONTENT_DIR' ) || defined( 'UPLOADS' ) || defined( 'WC_LOG_DIR' )
		|| defined( 'WP_HTTP_BLOCK_EXTERNAL' )
	) {
		throw new RuntimeException( 'The migration log test requires its own WordPress configuration before bootstrap.' );
	}

	define( 'WCPAY_MIGRATION_LOG_TEST_CHILD', true );
	define( 'WP_TESTS_CONFIG_FILE_PATH', $config );
	// The plugin test bootstrap supplies a default UPLOADS before loading the WP test config.
	require_once $config;
	$expected_prefix   = 'wpm_' . substr( $fixture_id[1], 0, 12 ) . '_';
	$actual_prefix     = $GLOBALS['table_prefix'] ?? null;
	$core              = $fixture_root . '/wordpress';
	$content           = $core . '/wp-content';
	$uploads           = 'wp-content/uploads';
	$logs              = $fixture_root . '/logs';
	$verified_settings = [
		'ABSPATH'                => $core . '/',
		'WP_CONTENT_DIR'         => $content,
		'UPLOADS'                => $uploads,
		'WC_LOG_DIR'             => $logs . '/',
		'WP_HTTP_BLOCK_EXTERNAL' => true,
	];
	foreach ( $verified_settings as $name => $value ) {
		if ( ! defined( $name ) || constant( $name ) !== $value ) {
			throw new RuntimeException( 'The migration log test refused to load unexpected WordPress settings.' );
		}
	}

	foreach ( [ $core, $content, $core . '/' . $uploads, $logs ] as $private_path ) {
		if ( realpath( $private_path ) !== $private_path ) {
			throw new RuntimeException( 'The migration log test refused to install outside its private directories.' );
		}
	}
	if ( $expected_prefix !== $actual_prefix ) {
		throw new RuntimeException( 'The migration log test refused to install outside its private table prefix.' );
	}

	// Install into the verified child prefix even if the parent reused its own tables.
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	putenv( 'WP_TESTS_SKIP_INSTALL' );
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
 * Filesystem cases that require their own WordPress and WooCommerce log storage.
 */
class WC_Payments_Subscription_Migration_File_Log_Handler_Test extends WCPAY_UnitTestCase {

	/**
	 * Parent process fixture containing the log directory and the incoming bootstrap settings.
	 *
	 * @var array{string, string, string, string|false, string|null}|null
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

		$temp_directory = realpath( get_temp_dir() );
		if ( false === $temp_directory || ! is_writable( $temp_directory ) ) {
			throw new RuntimeException( 'The migration log fixture needs a writable temporary directory.' );
		}

		$id        = bin2hex( random_bytes( 12 ) );
		$directory = trailingslashit( $temp_directory ) . 'wcpay-migration-' . $id;
		$prefix    = 'wpm_' . substr( $id, 0, 12 ) . '_';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
		if ( ! mkdir( $directory, 0700 ) ) {
			throw new RuntimeException( 'Could not create a private migration log directory.' );
		}

		$phpunit_config = $GLOBALS['__PHPUNIT_CONFIGURATION_FILE'] ?? null;
		try {
			if ( ! wp_mkdir_p( $directory . '/logs' ) ) {
				throw new RuntimeException( 'Could not create the isolated WooCommerce log directory.' );
			}
			self::prepare_child_core( $directory . '/wordpress' );
			self::write_child_configuration( $directory, $prefix );
			self::write_child_phpunit_configuration( $directory, $phpunit_config );
		} catch ( Throwable $error ) {
			self::remove_private_directory( $directory );
			throw $error;
		}

		self::$log_fixture                       = [ $directory, $prefix, $GLOBALS['__PHPUNIT_BOOTSTRAP'], getenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY' ), $phpunit_config ];
		$GLOBALS['__PHPUNIT_BOOTSTRAP']          = __FILE__;
		$GLOBALS['__PHPUNIT_CONFIGURATION_FILE'] = $directory . '/phpunit.xml';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		putenv( 'WCPAY_MIGRATION_LOG_TEST_DIRECTORY=' . trailingslashit( $directory ) );
	}

	/**
	 * Reuse the installed core code with a writable child-specific content directory.
	 *
	 * @param string $core Private core facade.
	 * @throws RuntimeException If the fixture cannot be prepared.
	 */
	private static function prepare_child_core( string $core ): void {
		if ( ! wp_mkdir_p( $core . '/wp-content/themes' ) || ! wp_mkdir_p( $core . '/wp-content/uploads' ) ) {
			throw new RuntimeException( 'Could not create the isolated WordPress content directories.' );
		}

		foreach ( [ 'wp-admin', 'wp-includes', 'wp-settings.php', 'index.php' ] as $entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink
			if ( ! symlink( ABSPATH . $entry, $core . '/' . $entry ) ) {
				throw new RuntimeException( 'Could not link the installed WordPress core code.' );
			}
		}
	}

	/**
	 * Carry PHPUnit's PHP settings to the child with fixture-owned constants supplied by its bootstrap.
	 *
	 * @param string      $directory Private fixture directory.
	 * @param string|null $original Incoming PHPUnit config file.
	 * @throws RuntimeException If the child configuration cannot be written.
	 */
	private static function write_child_phpunit_configuration( string $directory, ?string $original ): void {
		$configuration = new DOMDocument();
		$root          = $configuration->appendChild( $configuration->createElement( 'phpunit' ) );

		if ( null !== $original ) {
			$source = new DOMDocument();
			if ( ! $source->load( $original, LIBXML_NONET ) ) {
				throw new RuntimeException( 'Could not read the PHPUnit configuration.' );
			}
			$xpath        = new DOMXPath( $source );
			$php_settings = $xpath->query( '/phpunit/php' );
			$settings     = false === $php_settings ? null : $php_settings->item( 0 );
			if ( null !== $settings ) {
				$owned_constants = [ 'WP_TESTS_CONFIG_FILE_PATH', 'ABSPATH', 'WP_CONTENT_DIR', 'UPLOADS', 'WC_LOG_DIR', 'WP_HTTP_BLOCK_EXTERNAL' ];
				$constants       = $xpath->query( './const', $settings );
				foreach ( false === $constants ? [] : $constants as $setting ) {
					if ( $setting instanceof DOMElement && in_array( $setting->getAttribute( 'name' ), $owned_constants, true ) ) {
						$settings->removeChild( $setting );
					}
				}
				$root->appendChild( $configuration->importNode( $settings, true ) );
			}
		}

		if ( false === $configuration->save( $directory . '/phpunit.xml' ) ) {
			throw new RuntimeException( 'Could not write the isolated PHPUnit PHP settings.' );
		}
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

		$constants = [
			'ABSPATH'                => $directory . '/wordpress/',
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
			'WP_CONTENT_DIR'         => $directory . '/wordpress/wp-content',
			'WP_PLUGIN_DIR'          => WP_PLUGIN_DIR,
			'UPLOADS'                => 'wp-content/uploads',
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
				self::remove_private_directory( self::log_directory(), false );
			} elseif ( null !== self::$log_fixture ) {
				[ $directory, $prefix, $bootstrap, $previous_directory, $phpunit_config ] = self::$log_fixture;
				self::$log_fixture              = null;
				$GLOBALS['__PHPUNIT_BOOTSTRAP'] = $bootstrap;
				if ( null === $phpunit_config ) {
					unset( $GLOBALS['__PHPUNIT_CONFIGURATION_FILE'] );
				} else {
					$GLOBALS['__PHPUNIT_CONFIGURATION_FILE'] = $phpunit_config;
				}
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
	 * @param bool   $remove_root Whether to remove the directory after its contents.
	 */
	private static function remove_private_directory( string $directory, bool $remove_root = true ): void {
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
		if ( $remove_root ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			rmdir( $directory );
		}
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
	 * Tests that a migration log survives WooCommerce's day-based cleanup.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_extend_life_of_migration_file_logs() {
		$source = WC_Payments_Subscription_Migration_Log_Handler::HANDLE;
		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$logger->init_hooks();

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
}
