# Payment method lifecycle

How a payment method becomes available at checkout: the two independent pieces of state involved, where each lives, and what mutates them. Read this when working on the settings payment-methods list, `upe_enabled_payment_method_ids`, capability statuses, onboarding payment-method selection, or debugging why a method is missing at checkout.

## Key fact: two independent booleans

Most bugs in this area come from conflating two separate pieces of state:

| | **Permission** | **Merchant intent** |
|---|---|---|
| Question | May this account charge with this method? | Should this store offer it? |
| Owner | Stripe, gated by Transact | The WooCommerce store |
| Storage | Stripe account capability (`<x>_payments`) | Gateway option `upe_enabled_payment_method_ids` |
| Values | `active` / `pending` / `inactive` / `unrequested` (plus Transact-synthesized statuses below) | ID present in the array, or absent |
| Mutated by | Stripe review and capability requests | Merchant toggling in settings |

They are joined by `$payment_method_capability_key_map` in `includes/class-wc-payment-gateway-wcpay.php` (mapping internal ID to capability key, such as `klarna` -> `klarna_payments`, `apple_pay` -> `card_payments`).

**Checkout requires both.** Neither implies the other. A method is commonly `active` on the account while switched off in the store.

## The three layers

This plugin never talks to Stripe directly. Every capability read and write passes through Transact:

| Layer | Owns | Decides |
|---|---|---|
| **WC store (this plugin)** | `upe_enabled_payment_method_ids`, per-gateway `enabled`, cached account data | Merchant intent and checkout-time filtering (currency, amount limits, subscriptions, manual capture) |
| **Transact** | Availability rules, fee structures, and the cached account response | Which methods are available for a country, client version, and account; how Stripe statuses are reported |
| **Stripe** | Express account capabilities | Whether the account is actually permitted to charge (`active`, `pending`, `inactive`) |

A status the plugin reads is Transact's account of what Stripe says, and an enable request goes to Transact first (which may refuse it without contacting Stripe).

## Terminology trap

"Capability" means two unrelated things in this codebase:
- **Stripe capability:** `card_payments`, `klarna_payments` (account permission above).
- **Payment method capability:** `PaymentMethodCapability::TOKENIZATION`, `REFUNDS`, `BUY_NOW_PAY_LATER`, `CAPTURE_LATER`, `MULTI_CURRENCY`, `DOMESTIC_TRANSACTIONS_ONLY`, `EXPRESS_CHECKOUT` (`includes/payment-methods/Configs/Constants/`). Static code-only feature metadata that never leaves the plugin.

`KlarnaDefinition::get_capabilities()` returns the second kind; `KlarnaDefinition::get_stripe_id()` returns the first kind's key.

## Where client state lives

- **Definitions (`includes/payment-methods/Configs/Definitions/`):** One `PaymentMethodDefinitionInterface` class per method (internal ID, `get_stripe_id()`, supported currencies/countries, per-currency amount limits), registered in `PaymentMethodDefinitionRegistry`.
- **Merchant intent (`upe_enabled_payment_method_ids`, default `['card']`):** Duplicated into every gateway instance's settings and re-synced on every write. Always set up tests and local stores through the settings screen or `POST /wc/v3/payments/settings` via `rest_do_request()`, never by editing a single gateway's option row, or the copies drift and shortcode checkout breaks.
- **Per-gateway `enabled` flag:** `WC_Payments::init()` builds one `WC_Payment_Gateway_WCPay` per payment method (card plus one split gateway per other method), each with its own WC `enabled` option toggled via `enable()`/`disable()`. Redundant with `upe_enabled_payment_method_ids`, but load-bearing because WC Core's `WC_Payment_Gateway::is_available()` reads it. `register_gateway()` registers card once and skips Link.
- **Cached permission state (`wcpay_account_data` / `Database_Cache::ACCOUNT_KEY`):** Holds `capabilities` and `capability_requirements`. TTL is 2h in admin, 24h on front-end; failed fetches back off progressively (2/5/10/15 min). `get_upe_enabled_payment_method_statuses()` falls back to a synthetic `card_payments: active` when the cache has no capabilities at all. `account.updated` webhooks call `refresh_account_data()`.

## Status vocabulary

Transact rewrites raw Stripe statuses on every account read:

| Status | Origin |
|---|---|
| `active`, `pending`, `unrequested` | Stripe, passed through |
| `inactive` | Stripe, when not rewritten below |
| `pending_verification` | **Transact:** Stripe `inactive` + disabled reason `requirements.fields_needed` |
| `rejected` | **Transact:** Stripe `inactive` + disabled reason `rejected.*` (clients >= 6.8.0) |
| `disabled` | **Transact:** capability is `active` but switched off platform-wide |

Independently, Transact distinguishes two kinds of unavailability:
- **Unavailable platform-wide:** status rewritten to `disabled` (even if `active` on Stripe). Methods being retired for new merchants (such as P24) are exempt from this rewrite and kept in the fee list only when already `active`.
- **Unavailable for this account:** entry omitted from the response, which the plugin reads as `unrequested`, and any enable request is refused by Transact without contacting Stripe.

Client constants live in `client/settings/constants.js` (`upeCapabilityStatuses`); `disabled` is missing from them (see Settings UI semantics below).

## Checkout gate

`get_payment_method_ids_enabled_at_checkout()` shows a method only if all hold:
1. Present in `upe_enabled_payment_method_ids`.
2. Survives manual-capture filtering (when manual capture is on: card and Link only).
3. `is_enabled_at_checkout()` passes (subscription context, per-currency order total limits).
4. Currency is valid for the account's domestic currency (skipped in admin unless forced).
5. Capability status is strictly `active`.
6. Link is dropped if card is not also enabled.

Each gateway's `is_available()` also checks master gateway enabled, HTTPS in live mode, its own `enabled === 'yes'`, express-checkout placement rules, and Afterpay/Affirm shipping-address requirements on order-pay.

## Write path: enabling

`PUT /wc/v3/payments/settings` -> `update_enabled_payment_methods()` (`includes/admin/class-wc-rest-payments-settings-controller.php`):

1. **Manual-capture filter:** Drops methods that do not support manual capture (keeping Link) whenever manual capture will be active after the save. On a partial update enabling manual capture without `enabled_payment_method_ids`, the controller filters the stored enabled list directly and skips steps 2 and 3.
2. **Available intersection:** Intersects with `get_upe_available_payment_methods()` (registered definitions intersected with methods the account has Transact fees for; Apple Pay and Google Pay borrow card's fee entry). This is a client-side UX filter (filterable via `wcpay_upe_available_payment_methods`), not an enforcement boundary; Transact and Stripe enforce availability server-side.
3. **`request_unrequested_payment_methods()`:** For each method whose cached status is `unrequested` or absent, POSTs `accounts/capabilities` with `requested: true` via `Request_Account_Capability`. Transact validates against its whitelist and account availability before forwarding to Stripe (often returning `pending`, not `active`, so enabling in settings may not make the method live immediately).
4. Refreshes the account cache if any request changed a status.
5. Tracks added/removed methods, activates promotions and calls `enable()` on newly enabled split gateways, and calls `disable()` on removed ones.
6. Writes `upe_enabled_payment_method_ids` to **every** gateway instance.

## Write path: Klarna auto-enablement

`WCPay\Internal\Service\KlarnaAutoEnablementService` enables Klarna automatically when the account payload sets `klarna_auto_enablement_promo: true` (also the capability request `source` and `wcpay_klarna_auto_enablement_promo` state option name). Key invariants:

- **Trigger and timing:** `woocommerce_payments_account_refreshed` only schedules `PaymentMethodCapabilityRequestService::schedule_request()`; the Action Scheduler job performs server work. Refreshes firing before `wp_loaded` (such as `setup_theme` or Multi-Currency `init`) defer via `start_after_load()`. While the WooPayments gateway is disabled, it waits without writing state. Requires a live account in live mode (filterable via `wcpay_klarna_auto_enablement_requires_live_mode` for sandbox testing).
- **Request always sent; enabled only on completion:** Always sends the capability request (even if `klarna_payments` is already `active`) so the server records the promotion. Never enables Klarna inline during an account refresh, because a settings save that triggers a refresh would immediately overwrite the enabled list.
- **Skip guards (no server call):** Skips if Klarna is already enabled, the account has no Klarna fees, the store does not sell in the account's domestic currency (`currency_required`, avoiding `WC_Payments_Currency_Manager::maybe_add_missing_currencies()` adding a currency unasked), or another plugin's Klarna gateway is active (`duplicate_gateway`, including Klarna Checkout `kco`). Manual capture does not block Klarna.
- **One-shot terminal states and retries:** `skipped`, `failed`, and `activated` are terminal; only `requested` can activate. On `wcpay_payment_method_capability_request_completed`, an `active` result re-checks the flag, live environment, currency, and duplicates before enabling and syncing all gateways; non-active or failed chains stay `requested` with a 1-day `retry_at` and fail after `MAX_ATTEMPTS` (3). Disabling Klarna while `requested` via either main settings (`handle_gateway_settings_updated()`) or Klarna's split gateway settings (`handle_klarna_gateway_settings_updated()`) records `skipped` (`disabled_by_merchant`).
- **Cache-bypassing reads:** Both refresh and completion re-read state from the database bypassing option caches, and `activate()` clears and re-reads every gateway's settings before writing so concurrent merchant saves are not overwritten (there is no lock covering the brief moment between that read and the write).
- **Emails and notices:** Suppresses WC 10.7+'s `admin_payment_gateway_enabled` email during `enable()` (the server sends its own email; deferred emails and WC 8.5-10.6 are unaffected). Adds `WC_Payments_Notes_Klarna_Auto_Enabled` once (non-fatal) and shows dismissible Overview/Settings notices backed by `wcpay_klarna_auto_enablement_promo_dismissed`; unticking or saving Klarna off dismisses them permanently.

## Write path: disabling

Tracks event -> `disable()` on the split gateway -> removes ID from `upe_enabled_payment_method_ids` and re-syncs all gateways.

**Nothing is sent to Transact or Stripe.** There is no unrequest path anywhere in the plugin (`Request_Account_Capability` always sends `requested: true`; onboarding omits `false` entries rather than unrequesting them). Consequences:
- A Stripe account's capability set is a high-water mark of everything ever enabled, never current store configuration.
- Re-enabling is instant when the capability is still `active`.
- Stripe can still move an unused capability to `inactive` or `rejected` while disabled.

## Onboarding

- Transact creates new Express accounts with `card_payments` and `transfers` (plus US tax reporting) requested, merged with requested capabilities from the plugin.
- NOX preselection sends `{ payment_method: true|false }`; `WC_Payments_Onboarding_Service::get_account_data()` requests only `true` entries.
- `update_enabled_payment_methods_ids()` merges into the existing list. Link and WooPay are mutually exclusive (Link wins when both would be enabled).
- Test-drive accounts are custom Stripe accounts with every available method requested, ignoring merchant selection; converting to live deletes the test-drive account and creates a fresh Express account.
- Account reset / `account.deleted` resets the list to `['card']`.

## Settings UI semantics and special cases

`client/settings/payment-methods-list/use-payment-method-availability.tsx` allows toggling only for `active` and `unrequested`/absent; `pending`, `pending_verification`, `inactive`, and `rejected` block the toggle with a status chip.

- **Known gap (`disabled`):** `disabled` is unhandled in the client, so the settings UI renders the toggle as operable with no notice while the checkout gate silently drops the method.
- **Apple Pay / Google Pay key mismatch:** PHP maps both to `card_payments` (used by checkout gate and capability requests), but their definition classes derive `apple_pay_payments` / `google_pay_payments` as `stripe_key`. Because the account payload never carries those keys, the settings UI falls back to `unrequested` and keeps the toggle operable even while card is `pending` or `inactive`.
- **Link:** Real `link_payments` capability, filtered out when card is off, never registered as a WC gateway, mutually exclusive with WooPay.
- **WooPay:** Controlled by `platform_checkout` gateway option, not a Stripe capability.
- **Stale key-map entries:** `sofort`, `giropay`, and `jcb` remain in `$payment_method_capability_key_map` without definition classes.

## Common failure modes

| Symptom | Likely cause |
|---|---|
| Enabled in settings, absent at checkout | Capability not `active` (often `pending`), currency/amount limits, or manual capture filter |
| Toggle does nothing, no notice | Status is `disabled` (unhandled in client) |
| Apple/Google Pay toggle operable while card is `pending`/`inactive` | Settings UI looks up nonexistent `apple_pay_payments`/`google_pay_payments` keys |
| Missing from settings list entirely | No fee entry for the method on the account |
| Reappears as `pending_verification` after months off | Requirements lapsed while unused (capability stayed requested) |
| Settings and checkout disagree after country switch | `get_settings()` intersects stored list with available methods on read without deleting invalid entries |
| Stale status after Stripe change | Account cache TTL (2h admin / 24h front-end) if webhook has not landed |
| Shortcode checkout loses a method after `update_order_review` while Blocks keeps it | Gateway copies of `upe_enabled_payment_method_ids` drifted from editing one option row directly; `payment_fields()` swaps `WC_Payments_Checkout::$gateway` to the last split gateway rendered, which fragment refresh then reads. Re-save through the settings controller to re-sync |

## Related docs

- [payment-flow.md](payment-flow.md) - How a payment executes once a method is offered
- [capital-flow.md](capital-flow.md) - Same `wcpay_account_data` cache-authority pattern for Stripe Capital
