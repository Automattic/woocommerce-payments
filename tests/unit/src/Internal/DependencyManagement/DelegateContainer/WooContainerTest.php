<?php
/**
 * Class WooContainerTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\DependencyManagement\DelegateContainer;

use WCPAY_UnitTestCase;
use WCPay\Core\Mode;
use WCPay\Internal\DependencyManagement\DelegateContainer\WooContainer;
use Automattic\WooCommerce\Utilities\PluginUtil;

/**
 * Tests for the Woo delegate container.
 */
class WooContainerTest extends WCPAY_UnitTestCase {
	/**
	 * Holds the container, which will be tested.
	 *
	 * @var WooContainer
	 */
	private $sut;

	/**
	 * Sets up the container.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->sut = new WooContainer();
	}

	/**
	 * Makes sure that the container indicates that it has a certain class,
	 * and that it returns an instance of that very class.
	 */
	public function test_retrieval() {
		$this->assertTrue( $this->sut->has( PluginUtil::class ) );
		$this->assertInstanceOf( PluginUtil::class, $this->sut->get( PluginUtil::class ) );
	}

	/**
	 * Makes sure that WooCommerce's container is not asked about WooPayments' classes. The stand-in says yes to anything.
	 */
	public function test_woopayments_classes_are_not_looked_up_in_woocommerce() {
		$wc_container            = $GLOBALS['wc_container'];
		$GLOBALS['wc_container'] = new class() {
			public function has() {
				return true;
			}
		};

		try {
			$this->assertTrue( $this->sut->has( PluginUtil::class ) );
			$this->assertFalse( $this->sut->has( Mode::class ) );
			$this->assertFalse( $this->sut->has( '\\' . strtolower( Mode::class ) ) );
		} finally {
			$GLOBALS['wc_container'] = $wc_container;
		}
	}
}
