<?php
/**
 * Class WooContainer
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\DependencyManagement\DelegateContainer;

use ReflectionClass;
use WCPay\Container;
use WCPay\Vendor\Psr\Container\ContainerInterface;

/**
 * WooCommerce container delegate.
 *
 * This class refers to the WooCommerce container to allow
 * delegation within from within our primary container.
 */
class WooContainer implements ContainerInterface {
	/**
	 * Finds an entry of the container by its identifier and returns it.
	 *
	 * @param string $id Identifier of the entry to look for.
	 * @return mixed Entry.
	 */
	public function get( $id ) {
		return wc_get_container()->get( $id );
	}

	/**
	 * Returns true if the container can return an entry for the given identifier.
	 * Returns false otherwise.
	 *
	 * @param string $id Identifier of the entry to look for.
	 * @return bool
	 */
	public function has( $id ) {
		// Our own classes are never WooCommerce's to provide. The namespace is looked up, so that it can't go out of date.
		$own_namespace = ( new ReflectionClass( Container::class ) )->getNamespaceName() . '\\';
		if ( 0 === stripos( ltrim( $id, '\\' ), $own_namespace ) ) {
			return false;
		}

		return wc_get_container()->has( $id );
	}
}
