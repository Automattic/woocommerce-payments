<?php
/**
 * Class WC_Payments_Subscription_Migration_Log_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Constants;

/**
 * WC_Payments_Subscription_Migration_Log_Handler_Test unit tests.
 */
class WC_Payments_Subscription_Migration_Log_Handler_Test extends WCPAY_UnitTestCase {

	/**
	 * Test that the logger is called with the correct arguments.
	 */
	public function test_log() {
		$mock_logger = $this->getMockBuilder( 'WC_Logger' )
			->disableOriginalConstructor()
			->getMock();

		// Pin the source merchants use to find migration messages in WooCommerce logs.
		$mock_logger->expects( $this->once() )
			->method( 'debug' )
			->with( 'test message', [ 'source' => 'woopayments-subscription-migration' ] );

		$logger = new WC_Payments_Subscription_Migration_Log_Handler();
		$this->set_logger_property( $logger, $mock_logger );

		$logger->log( 'test message' );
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
			$db_handler = new WC_Log_Handler_DB();
			$db_logger  = new WC_Logger( [ $db_handler ] );
			$logger     = new WC_Payments_Subscription_Migration_Log_Handler();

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
			// Route the default logger to the temporary table without writing into a caller's open log.
			$default_logger = wc_get_logger();
			$handlers       = new ReflectionProperty( WC_Logger::class, 'handlers' );
			$handlers->setAccessible( true );
			$original_handlers = $handlers->getValue( $default_logger );
			$handlers->setValue( $default_logger, [ $db_handler ] );
			try {
				$logger->log( 'Retained migration record' );
			} finally {
				$handlers->setValue( $default_logger, $original_handlers );
			}

			$db_logger->debug( 'Expired WooCommerce record', [ 'source' => 'other-woocommerce-source' ] );
			$db_logger->debug( 'Current WooCommerce record', [ 'source' => 'other-woocommerce-source' ] );

			$old_timestamp = ( (int) gmdate( 'Y' ) - 1 ) . '-01-15 12:00:00';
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
			$this->assertNull( $after[0]['context'] );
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
