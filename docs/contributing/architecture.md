# Architecture and code placement

Read the sections relevant to the current task. Paths and commands are relative to the repository root unless stated otherwise.

## Payment request flow

Every payment flows through these layers in order. Do not skip a layer.

```
Checkout Form (JS) -> WC_Payment_Gateway_WCPay::process_payment()
  -> Request classes (includes/core/server/request/) -> Request::send()
    -> WC_Payments_API_Client::send_request() -> request()
      -> WC_Payments_Http::remote_request()
        -> Jetpack Connection Client
          -> https://public-api.wordpress.com/wpcom/v2/sites/{blog_id}/wcpay/{api}
            -> Transact-API backend -> Stripe
```

1. **Gateway layer (`includes/class-wc-payment-gateway-wcpay.php`):** Orchestrates payment flows (`process_payment()`, `process_refund()`, `capture_charge()`). Builds Request objects, configures setters, calls `send()`. Do not put business logic here.
2. **Request layer (`includes/core/server/request/`):** Always use typed Request classes for API calls (`Create_And_Confirm_Intention::create()` -> setters -> `$request->send()`). Validates Stripe ID prefixes and required fields, and exposes WordPress hooks. See `includes/core/README.md` and `includes/core/CONTRIBUTING.md`.
3. **API client (`includes/wc-payment-api/class-wc-payments-api-client.php`):** Low-level HTTP, idempotency keys, retries (3 retries, exponential backoff), response parsing. Do not call directly from gateway or feature code.
4. **HTTP / Jetpack layer (`includes/wc-payment-api/class-wc-payments-http.php`):** Delegates to `Jetpack\Connection\Client::remote_request()`. Do not modify directly.
5. **Frontend (`client/`):** React + TypeScript with `@wordpress/data` stores in `client/data/`. Checkout JS creates Stripe PaymentMethod or confirmation tokens client-side and passes the ID to PHP.

## PHP placement and lint rules

- **New PHP code belongs in `src/`** with PSR-4 class/file naming and DI registration. Prefer `WCPay\Internal\Service\PascalCaseService` in `src/Internal/Service/`, register services in the matching `src/Internal/DependencyManagement/ServiceProvider/*ServiceProvider.php`, resolve them through `wcpay_get_container()` from legacy `includes/` code, and place tests under `tests/unit/src/` with namespaced PascalCase test classes. Exceptions: extending existing legacy classes in `includes/`, or adding migrations in `includes/migrations/`.
- **PHPCS method ordering applies to `src/` only:** `SlevomatCodingStandard.Classes.ClassStructure` requires public, protected, then private methods in `src/*` and excludes `tests/`. Do not flag this sniff in `includes/` or `tests/`. Check `phpcs.xml.dist` and run PHPCS before claiming a lint violation.
- **Namespace caveat in `includes/`:** About a dozen files in `includes/` use the `WCPay` namespace (such as `class-wc-payments-checkout.php` and `class-database-cache.php`). Import or prefix global classes with `\` in those files, and run `composer run phpstan` before pushing cross-namespace references (PHPCS does not catch them).
- **No `declare(strict_types=1)` in `includes/`:** PHPCS requires the file docblock immediately after `<?php`. Files in `src/` may use strict types, `includes/` files must not.

## WooCommerce Core reference

WooPayments integrates with WooCommerce Core via base classes, hooks, and APIs. Check Core source in this order:

1. `../woocommerce/plugins/woocommerce/` (full checkout with git history, if present)
2. `docker/wordpress/wp-content/plugins/woocommerce/` (present when Docker is set up)
3. `./woocommerce/plugins/woocommerce/` (in CI)

Check WooCommerce Core whenever touching `WC_*` base classes, `woocommerce_`/`wc_` hooks, `WC()` singletons, `$order->set_status()`/`$order->update_status()` (trace what hooks and emails fire), or code hooked to `admin_init` or `init`.

## Performance and incident-derived rules

Local environments have fast MySQL and small datasets. A query that feels instant locally can add 25+ seconds on stores with tens of thousands of orders.

- **Per-request hook guard (INC-001):** Code running on `admin_init`, `init`, `wp_loaded`, `shutdown`, or other per-request hooks must not run direct database queries, external API calls, or heavy I/O. Trace new code paths back to their trigger hook. When a check is needed on a per-request hook, read an autoloaded `get_option()`, a transient with an appropriate TTL, or a value cached by an Action Scheduler job.
- **WooCommerce Admin Notes `can_be_added()` trap:** `NoteTraits::possibly_add_note()` only short-circuits via `note_exists()` after the note has been saved. While `can_be_added()` returns `false`, the note is never saved and `can_be_added()` runs on every `admin_init` indefinitely. Never put SQL queries or expensive work in `can_be_added()`.
- **Order meta queries:** Queries joining `wp_wc_orders_meta` or `wp_postmeta` must run asynchronously in background jobs, never inline on page load, and must use indexed lookups.
- **Batch status-change side effects (INC-001b):** Changing order statuses in bulk fires WooCommerce status hooks per order, which can trigger Stripe API calls (such as `cancel_authorizations_on_order_status_change`) and emails (such as `WC_Email_Cancelled_Order`). Remove unnecessary hooks with `remove_action()` before batch/migration status changes and restore them afterward.
- **Options in loops:** Do not call `update_option()` inside loops; accumulate changes in memory and write once.

## Feature-specific backend rules

- **Styles cache invalidation on plugin update:** `WC_Payments_Styles_Cache::compute_styles_cache_version()` in `includes/class-wc-payments-styles-cache.php` uses `WCPAY_VERSION_NUMBER`, while its cached options persist across updates. Keep `WC_Payments_Styles_Cache::handle_theme_change()` hooked to `woocommerce_woocommerce_payments_updated` so the styles version and stored WooPay appearance invalidate on update.
- **Abilities API registrations (`src/Internal/Abilities/AbilitiesRegistrar.php` and `src/Internal/Abilities/Domain/*.php`):** Each ability lives in `Domain/<AbilityName>.php` implementing `Automattic\WooCommerce\Abilities\AbilityDefinition`. When changing a backing REST controller callback, Request class, or capability gate, audit the matching Domain class (`annotations`, `input_schema`, `output_schema`, description). List abilities use the WC 10.9 paginated envelope (`{ <collection>: [...], total_pages, page, per_page }`) via `AbstractWCPayAbility`. The feature gates on `class_exists('\Automattic\WooCommerce\Internal\Abilities\AbilitiesLoader')` and no-ops on WC < 10.9. Register new abilities in `READ_ABILITY_CLASSES` (default) or `WRITE_ABILITY_CLASSES` (opt-in via `woocommerce_payments_write_abilities_enabled`) matching `readonly`; a registrar test enforces this. Keep bidirectional `@see` tags between each Domain class and its backing controller method, and run `pnpm run test:php -- --filter 'Abilities'` after changes.
- **Stored state around remote calls and background jobs:** Re-read state from the database at every decision point (account refreshes, Action Scheduler jobs, completion hooks), bypassing option caches. When removing an option from `alloptions`/`notoptions`, force-read the list before writing it back (`wp_cache_get( $key, 'options', true )`), as core does, so a persistent object cache does not receive a stale copy of all options. Check whether a job was lost by asking Action Scheduler if it is pending or running, not by timestamps alone. When fixing one race, trace and fix every read and write path together. Use `WC_Helper_Persistent_Object_Cache` (`tests/unit/helpers/`) to simulate a shared object cache in tests.
- **ExPlat experiments:** Assign on the Tracks anon-ID from `WC_Tracks_Client::get_identity()`. ExPlat joins assignments to Tracks events on identity, so any other key reports zero conversions silently. Do not read `$_COOKIE['tk_ai']` directly or mint an ID via `Jetpack_Tracks_Client` (they diverge when the cookie is absent and persist the wrong ID to user meta). Skip the experiment for `wpcom:user_id` identities (standalone Jetpack). Check consent with `WC_Site_Tracking::is_tracking_enabled()` (not the raw `woocommerce_allow_tracking` option, which misses kill-switch filters) before resolving identity, because identity resolution persists user meta. Implement this in `assignment_key()` on each `WCPay\Internal\Experiment\Experiment` subclass.
- **`rawurlencode()` query values before `add_query_arg()`:** `add_query_arg()` appends values as-is, so a `+` in a base64 anon-ID arrives as a space and breaks assignment joins. See `Experimental_Abtest::request_variation()`.

## Deep-dive references

**Core extensibility and DI:**
- [includes/core/README.md](../../includes/core/README.md) - Core API, Gateway Mode, Services, Request/Response
- [includes/core/CONTRIBUTING.md](../../includes/core/CONTRIBUTING.md) - Adding new Request classes
- [src/README.md](../../src/README.md) - DI container, PSR-4 structure, Proxy patterns

**Subsystem architecture (`docs/architecture/`):**
- [payment-flow.md](../architecture/payment-flow.md) - Checkout call chain, Link quirk, Blocks ECE dual path, Level 3, appearance cache, hooks
- [payment-method-lifecycle.md](../architecture/payment-method-lifecycle.md) - Stripe capability vs. `upe_enabled_payment_method_ids`, statuses, enable/disable paths, Klarna auto-enablement
- [mode-system.md](../architecture/mode-system.md) - Mode hierarchy (dev/test/live), dev masking test-mode-onboarding UI, dual frontend paths
- [capital-flow.md](../architecture/capital-flow.md) - Stripe Capital hosted acceptance flow, `wcpay-loan-offer` redirect, account cache gating
- [dispute-evidence.md](../architecture/dispute-evidence.md) - Dispute evidence matrix, two-tier resolution, `CUSTOMER_COMMUNICATION` repurposing, cover letter ordering
- [multi-currency-cache-mode.md](../architecture/multi-currency-cache-mode.md) - Cache-optimized multi-currency price rendering, skeleton markup, geolocation notice template
