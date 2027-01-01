# WooPayments mode system

Reference for how WooPayments determines its operating mode (live, test, dev). Source: `includes/core/class-mode.php`.

## Order payment mode

`_wcpay_mode` (`prod` or `test`) records the store mode when a WooPayments attempt started, not proof of how an order was paid. `process_payment_for_order()` writes it before the charge (so a declined attempt keeps it), and `capture_terminal_payment()` writes it before attaching a card reader payment. A takeover by another gateway at checkout removes it.

Permanent test-order deletion therefore also requires a WooPayments gateway, a transaction ID equal to `_intent_id`, and an accepted `_intention_status` (`succeeded`, `requires_capture`, or `processing`). Known limit: a declined test-mode attempt on an order already paid live rewrites the tag while the live payment stays current (requires switching live -> test while the order is still payable).

## Mode hierarchy

Dev mode sits at the top and forces everything below it to `true`:

```
dev_mode = true
  -> test_mode_onboarding = true  (always, when dev)
      -> test_mode = true         (always, when test_mode_onboarding)
```

How each flag is set in `maybe_init()`:
1. **`dev_mode`:** `true` if `WCPAY_DEV_MODE` is truthy, `wp_get_environment_type()` is `'development'` or `'staging'`, `wp_get_development_mode()` is non-empty, or the `wcpay_dev_mode` filter returns `true` (used by WCPay Dev Tools).
2. **`test_mode_onboarding`:** `true` if `dev_mode` is `true` OR `WC_Payments_Onboarding_Service::is_test_mode_enabled()` is `true` (`wcpay_onboarding_test_mode` option). Overridable via `wcpay_test_mode_onboarding`.
3. **`test_mode`:** `true` if `test_mode_onboarding` is `true` OR gateway setting `test_mode === 'yes'` (`woocommerce_woocommerce_payments_settings`). Overridable via `wcpay_test_mode`.

**Key implication:** In any dev environment, `is_test_mode_onboarding()` is always `true`.

## UI consequences

| Condition | Settings page | Overview banner |
|---|---|---|
| `is_dev()` only | Dev mode notice, test mode checkbox visible | Dev mode banner |
| `is_test_mode_onboarding()` | Test mode checkbox **hidden** (forced on) | Sandbox/test-account messaging |
| `is_test()` only | Test mode checkbox checked | Test mode banner |

Because dev mode forces `is_test_mode_onboarding() === true`, dev-mode-specific UI is masked in a standard dev environment. Override `wcpay_test_mode_onboarding` to `false` to inspect dev-mode-only UI.

## Frontend data flow

Mode state reaches the frontend through two independent paths that must stay in sync:
1. **`wcpaySettings` JS global:** Set in `WC_Payments_Admin::get_js_settings()` (`includes/admin/class-wc-payments-admin.php`) as `devMode`, `testModeOnboarding`, `testMode`. Read via `isInDevMode()`, `isInTestMode()`, `isInTestModeOnboarding()`.
2. **`@wordpress/data` settings store:** Fetched from `GET /wc/v3/payments/settings` as `is_dev_mode_enabled`, `is_test_mode_onboarding`, `is_test_mode_enabled`. Read via `useDevMode()`, `useTestModeOnboarding()`, `useTestMode()`.

Changing only one path makes the UI appear right on initial render and break after the store fetch (or vice versa). Always verify both.

## WCPay Dev Tools and debugging

The WCPay Dev Tools plugin hooks `wcpay_dev_mode` and manages `wcpay_onboarding_test_mode`; check its state whenever debugging mode issues.

Useful testing filters:
```php
add_filter( 'wcpay_dev_mode', '__return_false' );
add_filter( 'wcpay_test_mode_onboarding', '__return_false' );
add_filter( 'wcpay_test_mode', '__return_true' );
```

To inspect live state, check `GET /wp-json/wc/v3/payments/settings` or check `WC_Payments::mode()` (`is_dev()`, `is_test_mode_onboarding()`, `is_test()`). If editing `class-mode.php` directly in Docker, clear OPcache with `docker compose exec wordpress apache2ctl graceful`.
