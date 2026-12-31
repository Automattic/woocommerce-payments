# Multi-Currency cache-optimized mode

Internal reference for cache-optimized multi-currency rendering, which allows full-page caching of catalog/product pages while converting prices client-side. For the public browser API (`window.wcpayAsyncCurrency`) and price-type rounding/charm rules, see [docs/multi-currency-async-currency-api.md](../multi-currency-async-currency-api.md).

## Component map

| Component | File | Role |
|---|---|---|
| `AsyncPriceRenderer` | `includes/multi-currency/AsyncPriceRenderer.php` | Hooks `wc_price`, wraps prices with cacheable skeleton markup, enqueues storefront JS |
| `WCPayAsyncPriceRenderer` | `includes/multi-currency/client/async-renderer/index.ts` | Fetches currency config, converts skeletons to formatted prices, displays geolocation notice |
| Public REST endpoint | `includes/multi-currency/RestController.php` (`GET /wc/v3/payments/multi-currency/public/config`) | Returns rates, formatting, selected currency, geolocation notice (`Cache-Control: private, max-age=300`) |
| Geolocation notice template | `includes/multi-currency/MultiCurrency.php` (`display_geolocation_currency_update_notice()`) | Prints `<template>` for the geolocation notice |

## Gating conditions

`AsyncPriceRenderer::init_hooks()` activates only when all hold:
1. `is_cache_optimized_mode()` (feature flag + rendering mode `'cache'`).
2. Not admin, cron, or an admin API request.
3. `! has_active_session()` (once a WC session exists, `FrontendPrices` converts server-side).
4. Not a Store API request (`should_use_async_rendering()`).
5. `is_using_auto_currency_switching()` in `MultiCurrency::init()`.

When a URL switch (`?currency=`) is pending (`has_pending_currency_switch()`), `MultiCurrency::init()` skips the async renderer so `FrontendPrices` creates a session for that request.

## Skeleton markup and conversion

- The wrapper reuses `woocommerce-Price-amount amount` (`<span class="woocommerce-Price-amount amount wcpay-async-price" data-wcpay-price="19.99" data-wcpay-price-type="product">`) with no extra nesting so theme selectors like `.price > .woocommerce-Price-amount` still match.
- `<bdi class="wcpay-price-skeleton">` matches `wc_price()`'s `<bdi>`, and `.screen-reader-text.wcpay-price-placeholder` holds the default-currency price for crawlers and screen readers without defeating page caching.
- `data-wcpay-price-type` defaults to `product` and is filterable via `wcpay_multi_currency_async_price_type`. **Keep JS and PHP rounding/charm rules in sync** with `MultiCurrency::get_price()` and `get_adjusted_price()`.
- After conversion, JS removes the skeleton and placeholder, appends a `<bdi>` containing `<span class="woocommerce-Price-currencySymbol">`, and adds `.wcpay-price-converted`.

## Non-obvious gotchas

- **Decode `defaultCurrency.symbol` before `wp_localize_script`:** `get_woocommerce_currency_symbol()` returns HTML entities (`&#36;`, `&euro;`). Always decode with `html_entity_decode( ..., ENT_QUOTES | ENT_HTML5, 'UTF-8' )` when injecting `wcpayAsyncPriceConfig`, or `textContent` renders raw entity strings like `&#36;5.00`.
- **Why `formatPrice()` / `buildPriceBdi()` do not reuse `formatCurrency`:** `includes/multi-currency/client/utils/currency/index.js` depends on admin-only `wcpaySettings`, `@woocommerce/currency`, and `lodash`, none of which are available on the storefront. `formatPrice()` uses `Decimal.toFixed()` (always dot-notation) and `buildPriceBdi()` assembles the `<bdi>` element directly.
- **Error fallback order:** When the config fetch fails, `showErrorState()` formats `data-wcpay-price` using store-wide `wcpayAsyncPriceConfig.defaultCurrency`, falling back to an em dash (`—`, `.wcpay-price-error`).

## Geolocation notice

Cached pages cannot print visitor-specific country names, so `display_geolocation_currency_update_notice()` prints `<template id="wcpay-geolocation-notice">` at `wp_footer`, and JS fills `[data-wcpay-notice-country]` / `[data-wcpay-notice-currency]` from `/public/config`:

- **Why `<template>`:** WooCommerce's `woocommerce.js` unhides every `.woocommerce-store-notice` on DOM ready. A `<template>` keeps an unpopulated notice out of the DOM until config loads.
- **Single `wp_footer` hook for both modes:** Registered before the async early return in `update_selected_currency_by_geolocation()`, so unhooking `display_geolocation_currency_update_notice` hides it in both modes.
- **Dismissal ID hashing:** `id` is `md5( $message ) . '2'` hashed from the **undecoded** message built by `get_geolocation_notice()` so server and async IDs match. Decode only the returned `country_name`/`currency_name` via `WC_Payments_Utils::decode_html_entities()` for `textContent`.
- **Dismissal cookie:** Because `woocommerce.js` binds before config arrives, the async renderer handles the dismiss click itself using WooCommerce's `store_notice<id>=hidden` cookie so dismissals persist across cached and session-backed pages.
- **REST context for filters:** `wcpay_multi_currency_override_notice_country` and `wcpay_multi_currency_override_notice_currency_name` run in `/public/config` with no cart, customer, or session; returning `null` yields an empty name.
- **Known limits:** Notice appears only after config resolves, and multilingual sites may resolve REST names in a different language than the cached page (changing the `id` hash and breaking dismissal carry-over).
