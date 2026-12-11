<?php
/**
 * Script asset manifest fixture shaped like the WooPay save-user bundle's (`dist/woopay.asset.php`), which lists the
 * WooCommerce Blocks checkout packages its block checkout section imports.
 *
 * @package WooCommerce\Payments\Tests
 */

return [
	'dependencies' => [ 'react', 'react-dom', 'react-jsx-runtime', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data', 'wp-dom-ready', 'wp-i18n', 'wp-polyfill' ],
	'version'      => 'test',
];
