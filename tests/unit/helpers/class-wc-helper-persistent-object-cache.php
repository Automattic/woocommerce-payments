<?php
/**
 * Class WC_Helper_Persistent_Object_Cache
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Object cache that behaves like a persistent one shared between requests: each request keeps its own copy of what it
 * read, and only a forced read sees what other requests saved since.
 */
class WC_Helper_Persistent_Object_Cache extends \WP_Object_Cache {
	/**
	 * Values in the shared cache, by group and key.
	 *
	 * @var array
	 */
	private $shared = [];

	/**
	 * Saves a value in the shared cache only, as another request would.
	 *
	 * @param string $key  Key in the `options` group.
	 * @param mixed  $data Value.
	 */
	public function save_in_another_request( string $key, $data ): void {
		$this->shared['options'][ $key ] = $data;
	}

	/**
	 * Returns a value from the shared cache.
	 *
	 * @param string $key Key in the `options` group.
	 *
	 * @return mixed
	 */
	public function get_shared( string $key ) {
		return $this->shared['options'][ $key ] ?? null;
	}

	/**
	 * {@inheritDoc}
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$this->shared[ $group ][ $key ] = $data;
		return parent::set( $key, $data, $group, $expire );
	}

	/**
	 * {@inheritDoc}
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		if ( $force && isset( $this->shared[ $group ] ) && array_key_exists( $key, $this->shared[ $group ] ) ) {
			parent::set( $key, $this->shared[ $group ][ $key ], $group );
		}
		return parent::get( $key, $group, $force, $found );
	}

	/**
	 * {@inheritDoc}
	 */
	public function delete( $key, $group = 'default', $deprecated = false ) {
		unset( $this->shared[ $group ][ $key ] );
		return parent::delete( $key, $group, $deprecated );
	}
}
