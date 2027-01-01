# Converting Browser-Side Prices in Cache-Optimized Mode

## Purpose

In cache-optimized rendering mode, a visitor without a session gets the cached page in the store currency. The async price renderer then converts every price the server printed with `wc_price()` into the visitor's currency. For internal implementation details (skeleton markup, gating, and geolocation notice template), see [docs/architecture/multi-currency-cache-mode.md](architecture/multi-currency-cache-mode.md).

Some extensions calculate prices in the browser instead, such as product configurators that add up the options a shopper picks. The renderer never sees those amounts. `window.wcpayAsyncCurrency` lets these scripts convert and format their amounts the same way the renderer converts the rest of the page, so the totals show the same currency as everything around them.

## Detecting the API

`window.wcpayAsyncCurrency` exists only when the page uses cache-optimized mode, which is usually for visitors without a session. The script loads in the footer, so check for the API once the DOM is ready:

```js
document.addEventListener( 'DOMContentLoaded', async () => {
	const api = window.wcpayAsyncCurrency;

	if ( typeof api?.convert !== 'function' ) {
		// No async conversion on this page. Prices from the server are
		// already in the visitor's currency, so use them as they are.
		return;
	}

	await api.ready;
	// Convert and format amounts here.
} );
```

Releases before `version` was added expose only `ready`, so check for `convert` rather than for the object itself. `version` is `1` for the API described here. It increases if the API changes.

Don't list WooPayments' renderer script as a dependency of your own script. That would load it on pages that don't use cache-optimized mode.

## Waiting for `ready`

`ready` resolves once the currency config has loaded, or has failed to load. Call the other functions only after it resolves.

If they are called earlier, they return amounts and formatting in the store currency, while the page's own prices are about to convert. The first such call logs a warning in the console.

`ready` resolves to the selected currency code in lowercase, e.g. `'usd'`. `getCurrency().code` is uppercase, e.g. `'USD'`.

If the config fails to load, `ready` still resolves. `convert()` then returns amounts unchanged, and `format()` and `getCurrency()` use the store currency. The renderer shows the page's own prices in the store currency in that case, so totals still match the rest of the page.

## `convert( amount, type = 'product' )`

Converts one store-currency price to the selected currency and returns a number. It applies the same rate, rounding and charm pricing as the server.

**Convert each unit price, then multiply and add.** Rounding and charm pricing are applied on every call, so converting a total gives a different amount from the one the cart charges. Once the shopper has a session, the server converts each unit price and then multiplies and sums them.

For example, with EUR at 0.85, rounding to 1 and charm pricing of -0.01, three $16 caps cost 41,97 € in the cart. Each cap converts to 13,99 €. Converting the $48 total instead gives 40,99 €.

```js
const total = items.reduce(
	( sum, item ) => sum + wcpayAsyncCurrency.convert( item.price ) * item.quantity,
	0
);
wcpayAsyncCurrency.format( total ); // '41,97 €', matching the cart
```

Convert the same price the server would convert. If your extension discounts or otherwise adjusts a product's price on the server before WooPayments converts it, convert the adjusted price.

`type` matches the price types used on the server:

| Type | Rounding | Charm pricing |
| --- | --- | --- |
| `product` (default) | Currency rounding setting | Yes |
| `shipping` | Currency rounding setting | Only if charm pricing applies to shipping |
| `tax`, `coupon`, `exchange_rate` | Currency decimals | No |

Any other type throws a `TypeError`.

## `format( amount )`

Formats an amount that is already converted, with the currency symbol, separators and decimals of the selected currency, e.g. `'$30.80'` or `'30,80 €'`.

It returns plain text. Insert it with `textContent`, not `innerHTML`.

## `getCurrency()`

Returns the currency prices are displayed in:

```js
{
	code: 'EUR',
	symbol: '€',
	decimals: 2,
	decimal_sep: ',',
	thousand_sep: '.',
	symbol_pos: 'right_space', // 'left', 'left_space', 'right' or 'right_space'
}
```

It returns a copy, so changing it has no effect. Exchange rates, rounding and charm pricing are not exposed. Use `convert()` for amounts.

It returns `null` only if no currency data is available at all.

## Invalid amounts

`convert()` and `format()` accept finite numbers and plain decimal strings such as `'10'`, `'1.50'` or `'.5'`. Anything else throws a `TypeError`, both before and after the config loads. This includes empty strings, locale-formatted strings such as `'1,50'`, strings with a currency symbol, `NaN`, `Infinity`, `null` and `undefined`.

Parse values read from inputs or the page into numbers before passing them in.
