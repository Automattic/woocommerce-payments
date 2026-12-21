# Payment Flow — Detailed Reference

**Last updated:** 2026-12-21

This documents the exact call chain for payment operations in WooPayments. Read this when working on payment processing, refunds, or API communication.

## Payment Intent Creation (Checkout)

### 1. Gateway Entry

**`WC_Payment_Gateway_WCPay::process_payment($order_id)`** _(called by WC Core)_
- Refuses a renewal or resubscribe whose currency differs from its subscription's (`get_subscription_in_another_currency()`, read from the order's relations, and from the cart only during a verified WooPay preflight check), before any request to the server; returns `failure` with a notice and keeps the order's status. The `wcpay_refuse_subscription_payment_in_another_currency` filter returning false lets the payment continue, for currency switchers that convert renewal carts
- Validates fraud prevention token via `Fraud_Prevention_Service`
- Checks the rate limiter and reserves an attempt via `$this->failed_transaction_rate_limiter->is_limited_or_reserve()`; a counted decline keeps it, and anything else releases it
- Delegates to `process_payment_for_order($cart, $payment_information)`

### 2. Payment Processing

**`WC_Payment_Gateway_WCPay::process_payment_for_order()`**
- Manages customer details via `manage_customer_details_for_order()`
- Handles zero-amount orders (skips intent creation)
- Multiple paths depending on context:
  - **WooPay pre-created intents**: calls `Get_Intention::create($intent_id)->send()`
  - **Deferred intent creation** (e.g. confirmation tokens): creates `Create_Intention` first, then confirms separately
  - **Standard flow**: creates and confirms in one step via `Create_And_Confirm_Intention`

```php
// Example: the standard create-and-confirm flow (not the only path)
$request = Create_And_Confirm_Intention::create();
$request->set_amount( WC_Payments_Utils::prepare_amount( $amount, $currency ) );
$request->set_currency_code( strtolower( $currency ) );
$request->set_payment_method( $payment_method_id );  // pm_xxx or confirmation token
$request->set_customer( $customer_id );               // cus_xxx
$request->set_capture_method( $manual ? 'manual' : 'automatic' );
$request->set_metadata( $metadata );
$request->set_level3( $level3_data );
$request->set_payment_methods( $payment_methods );     // ['card'], ['card', 'link'], etc.
$response = $request->send();
```

### Link Charge Quirk

Stripe returns `payment_method_details.type = 'card'` (not `'link'`) in charge objects for Link payments, because Link wraps a stored card. To correctly identify Link:
- **Don't** rely on `charge.payment_method_details.type` — it's `'card'` for Link
- **Do** check `card.wallet.type === 'link'` via `WC_Payment_Gateway_WCPay::is_link_card_wallet()`, or the saved token type (`WC_Payment_Token_WCPay_Link`)

### 3. Request Execution

**`Request::send()`** (final method, cannot be overridden)
1. Gets WordPress hook name via `$this->get_hook()` (e.g., `wcpay_create_and_confirm_intent_request`)
2. Calls `apply_filters($hook, $this)` — allows extensions to modify the request
3. Calls `$this->api_client->send_request($this)`
4. Formats response via `$this->format_response($response)`

### 4. API Client

**`WC_Payments_API_Client::send_request(Request $request)`**
- Extracts params, API path, and method from the Request object
- Delegates to `protected request($params, $api, $method, ...)`

**`WC_Payments_API_Client::request()`**
1. Applies filter `wcpay_api_request_params`
2. Builds URL: `https://public-api.wordpress.com/wpcom/v2/sites/{blog_id}/wcpay/{api}`
3. POST requests get an Idempotency-Key header (UUID)
4. Applies filter `wcpay_api_request_headers`
5. Retry loop: up to 3 retries, 250ms exponential backoff, 70s timeout
6. Calls `$this->http_client->remote_request($request_args, $body, ...)`
7. Applies filter `wcpay_api_request_response`
8. Validates response via `check_response_for_errors()`

### 5. HTTP Transport

**`WC_Payments_Http::remote_request()`**
- Validates Jetpack connection
- Injects `blog_id` into URL
- Calls `Jetpack\Connection\Client::remote_request()` — handles HTTPS and token signing

## Refund Flow

**`WC_Payment_Gateway_WCPay::process_refund($order_id, $amount, $reason)`**
- Validates order exists and payment is captured
- Gets charge ID: `$this->order_service->get_charge_id_for_order($order)`

```php
$request = Refund_Charge::create();
$request->set_charge( $charge_id );    // ch_xxx or py_xxx
$request->set_amount( WC_Payments_Utils::prepare_amount( $amount, $currency ) );
$request->set_reason( $reason );       // 'duplicate', 'fraudulent', 'requested_by_customer'
$refund = $request->send();
```

Same layers: Request → API Client → HTTP → Jetpack → wpcom → Stripe.

## Dispute Webhook Flow

**`WC_Payments_Webhook_Processing_Service::process_webhook_dispute_closed()`**
- Reads `charge`, `status`, and `id` from the webhook event object
- Fetches dispute summary via `$this->api_client->get_dispute_summary($dispute_id)` (wrapped in try/catch — non-fatal)
- Calls `$this->order_service->mark_payment_dispute_closed($order, $charge_id, $status, $dispute_summary)`

**`WC_Payments_Order_Service::mark_payment_dispute_closed()`**
- Lost disputes: creates a refund via `wc_create_refund()` using disputed amount (capped at `$order->get_remaining_refund_amount()`)
- Won disputes: restores order to previous status

**Important:** The API client's `get_dispute_summary()` is called directly (not via a Request class) because it's a simple GET used only in webhook processing. This is an accepted exception to the "always use Request classes" rule for internal/webhook-only endpoints.

## Frontend Checkout (JS)

### Blocks Checkout (`client/checkout/blocks/payment-processor.js`)

1. `onPaymentSetup` hook: validates Stripe Elements, creates PaymentMethod via `stripe.createPaymentMethod({ elements })`
2. Returns `pm_xxx` ID in `meta.paymentMethodData['wcpay-payment-method']`
3. WooCommerce Blocks sends this to PHP via the Store API
4. `onCheckoutSuccess` hook: handles 3DS confirmation via `stripe.handleNextAction()` or `stripe.confirmCardPayment()`

### Express Checkout in Blocks (ECE)

Express checkout buttons (Apple Pay, Google Pay, Amazon Pay) in WooCommerce block-based Cart/Checkout use a **dual data path** — bugs often arise from these paths being out of sync:

1. **Registration data** — `isPaymentRequestEnabled` from `get_payment_method_data()` → WC Blocks registry → `getUPEConfig()`. Controls whether `registerExpressPaymentMethod()` is called.
2. **Runtime data** — `wcpayExpressCheckoutParams` from `wp_localize_script()` in the Express Checkout Button Handler's `scripts()` method. Provides `enabled_methods` for the current page context.

Key difference from shortcode path: The shortcode path uses `should_show_express_checkout_button()` to prevent script loading entirely. The blocks path loads `WCPAY_BLOCKS_CHECKOUT` via `WC_Payments_Blocks_Payment_Method::get_payment_method_script_handles()` unconditionally — visibility must be controlled via `canMakePayment` callbacks and `enabled_methods`.

**Location settings model (since 10.4.0):** `express_checkout_{location}_methods` options (e.g., `express_checkout_cart_methods`). Values: `'payment_request'` = Apple Pay/Google Pay, `'amazon_pay'` = Amazon Pay.

### JS API Client (`client/checkout/api/index.js`)

- `WCPayAPI` class wraps Stripe interactions
- `getStripeForUPE(paymentMethodType)` — gets Stripe instance
- `confirmIntent(redirectUrl, shouldSavePaymentMethod, usedIsolatedCart)` — handles post-payment confirmation; `usedIsolatedCart` keeps the shopper's regular cart when a product-page express order used its own cart
- AJAX calls to `update_order_status` action for server-side status updates

## Data Transformations

**Amount conversion:** `WC_Payments_Utils::prepare_amount($amount, $currency)` converts decimal amounts (99.99) to cents (9999). Zero-decimal currencies (JPY) are handled automatically.

**Metadata structure:**
```php
[
    'order_id'     => $order_id,
    'order_key'    => $order->get_order_key(),
    'customer_id'  => $customer_id,
    'site_url'     => get_site_url(),
    'blog_id'      => $blog_id,
    'paid_on_woopay' => boolean,
]
```

**Level 3 data:** Extracted from order line items for corporate card interchange fee reduction. Generated by `Level3Service::get_data_from_order()`. Stripe needs the lines to match the amount exactly: small gaps get a `rounding-fix` line, bigger gaps drop the data. A rejection fails confirmation-token payments (Apple Pay, Google Pay, Amazon Pay), which can't be retried.

## Request Modification Hooks

| Hook | When | Class |
|------|------|-------|
| `wcpay_create_and_confirm_intent_request` | Before sending create+confirm intent | `Create_And_Confirm_Intention` |
| `wcpay_create_intent_request` | Before sending create intent | `Create_Intention` |
| `wcpay_get_intent_request` | Before sending get intent | `Get_Intention` |
| `wcpay_refund_charge_request` | Before sending refund | `Refund_Charge` |
| `wcpay_api_request_params` | Before building HTTP request | `WC_Payments_API_Client` |
| `wcpay_api_request_headers` | Before sending HTTP request | `WC_Payments_API_Client` |
| `wcpay_api_request_response` | After receiving HTTP response | `WC_Payments_API_Client` |

## Subscription Payment Method Change Flow

When a customer changes their subscription's payment method, the order total is $0. Two paths exist:
- **Saved token path** (`$save_payment_method_to_store = true`): Skips zero-amount shortcut, creates a SetupIntent to confirm the payment method. After confirmation, `WC_Subscriptions_Change_Payment_Gateway::update_payment_method()` is called.
- **New payment method path**: Frontend handles SetupIntent confirmation, then `update_order_status()` saves the token and updates the subscription.

The functional flow works for all token types (CC, Link, Amazon Pay). Display logic is separate — order notes and `set_payment_method_title()` must handle each token type explicitly.

Key files: `trait-wc-payment-gateway-wcpay-subscriptions.php` (subscription hooks, token title helpers), gateway `process_payment_for_order()` (zero-amount path at ~line 1564).

## Common Request Classes

| Class | API Path | Method | Use Case |
|-------|----------|--------|----------|
| `Create_And_Confirm_Intention` | `intentions` | POST | Standard checkout payment |
| `Create_Intention` | `intentions` | POST | Deferred confirmation (WooPay) |
| `Get_Intention` | `intentions/{id}` | GET | Retrieve intent status |
| `Capture_Intention` | `intentions/{id}/capture` | POST | Capture authorized payment |
| `Cancel_Intention` | `intentions/{id}/cancel` | POST | Cancel authorized payment |
| `Refund_Charge` | `refunds` | POST | Process refund |
| `List_Transactions` | `transactions` | GET | Admin transaction list |
| `List_Disputes` | `disputes` | GET | Admin dispute list |
| (direct) | `disputes/{id}/summary` | GET | Fetch dispute summary (webhook-only, no Request class) |

## Stripe Elements Appearance Caching

Appearance objects for Stripe Elements are cached **client-side in localStorage** (`wcpay_appearance_<location>`). The cache is versioned via `stylesCacheVersion` (MD5 hash of theme styles + plugin version), passed from PHP through `wcpayConfig`. Each entry also stores the top document body's computed background and text colors (`pageColors`; the `<html>` background stands in when the body's is mostly transparent, matching the appearance extractor's rule; colors read on a wp-admin page such as the editor are prefixed `admin|`, so they never match the storefront), and is reused only while both the version and those colors match, so a shopper switching the storefront between light and dark mode gets a fresh appearance on the next load. The version alone can't see that switch. A theme that recolors only the checkout panel or another wrapper, leaving the body and `<html>` colors unchanged, still gets the cached entry, even though the extractor reads the panel's background first.

**Locations:** `checkout`, `blocks_checkout`, `bnpl_product_page`, `bnpl_cart_block`, `add_payment_method`

**Cache flow:** `getCachedAppearance()` → cache hit (version and page colors match)? return it : `getAppearance(location)` → `dispatchAppearanceEvent(appearance, location)` → `setCachedAppearance(location, version, appearance)`

**CustomEvent hook:** `wcpay_elements_appearance` — synchronous CustomEvent dispatched before caching. Merchants modify `event.detail.appearance` in place. Replaces the removed PHP `apply_filters('wcpay_elements_appearance')`.

**Dark icon detection (server-rendered pages):** The order success page uses `data-dark-src` on `<img>` tags + inline JS in `wp_footer` that computes background luminance via `getComputedStyle()` to swap icons for dark themes.

**Key files:** `client/utils/appearance-cache.js`, `client/checkout/classic/payment-processing.js`, `client/checkout/blocks/payment-elements.js`, `includes/class-wc-payments-order-success-page.php`

## Plugin Initialization Chain

```
woocommerce-payments.php (plugin file)
  → WC_Payments::init()
    → Creates WC_Payments_API_Client (with WC_Payments_Http)
    → Creates one WC_Payment_Gateway_WCPay per payment method (card gateway + a split
      gateway for each other registered method), with api_client, account, customer_service, ...
    → Registers gateways via 'woocommerce_payment_gateways' filter (card once; Link is skipped)
    → Registers Blocks integration via 'woocommerce_blocks_payment_method_type_registration'
    → Creates 25+ service instances (Account, Customer, Token, Order, Webhook, etc.)
```
