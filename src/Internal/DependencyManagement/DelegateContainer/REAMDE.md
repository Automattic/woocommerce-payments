# WooPayments Delegate Containers

This directory contains two containers:

1. `WCPay\Internal\DependencyManagement\DelegateContainer\LegacyContainer`
2. `WCPay\Internal\DependencyManagement\DelegateContainer\WooContainer`

Both of those are classes, which implement the PSR-11 container interface, and are provided as delegate containers to `WCPay\Container`. This means that whenever a class is requested, and the service providers within `WCPay\Internal\Dependencymanagement\ServiceProvider` do not provide the requested class, the main container will delegate the resolution to both of those containers, in the order above.

## `WooContainer`

`WCPay\Internal\DependencyManagement\DelegateContainer\WooContainer` is a simple class, which delegates its `has` and `get` methods to the corresponding methods of the [Woo core container](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce/src#the-container), available through `wc_get_container()`. Classes in WooPayments' own namespace, `WCPay`, are never looked up there.

🔗 Please read the [core docs](https://github.com/woocommerce/woocommerce/tree/trunk/plugins/woocommerce/src#the-container) for more information.

## `LegacyContainer`

[`LegacyContainer`](LegacyContainer.php) serves classes from `includes`. Its `INSTANCE_METHODS` constant lists every class it supports, and the private method that returns the instance of each:

```php
class LegacyContainer implements ContainerInterface {
	private const INSTANCE_METHODS = [
		\WCPay\Core\Mode::class => 'get_wcpay_core_mode_instance',
	];

	private function get_wcpay_core_mode_instance() {
		return WC_Payments::mode();
	}
}
```

### Adding classes

If you need support for another class, please add the necessary method, and list the class in `INSTANCE_METHODS`.

⚠️ Don't forget to add another test to `WCPay\Tests\Internal\DependencyManagement\DelegateContainer\LegacyContainerTest`. 

This is the only way to make sure that changes within `includes` would not break dependencies within `src`.
