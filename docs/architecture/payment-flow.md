# Payment flow

Exact call chain, exceptions, and non-obvious invariants for payment processing, refunds, webhooks, and Stripe Elements appearance caching.

## Payment intent creation (checkout)

1. **`WC_Payment_Gateway_WCPay::process_payment( $order_id )`** (called by WooCommerce Core):
   - Refuses a renewal or resubscribe whose currency differs from its subscription's (`get_subscription_in_another_currency()`, read from order relations, and from the cart only during a verified WooPay preflight check) before any server request. Returns `failure` with a notice and preserves the order status. Returning `false` from `wcpay_refuse_subscription_payment_in_another_currency` allows currency switchers that convert renewal carts to proceed.
   - Validates the fraud prevention token via `Fraud_Prevention_Service`.
   - Checks and reserves a rate-limiter attempt via `$this->failed_transaction_rate_limiter->is_limited_or_reserve()`; a counted decline keeps it, anything else releases it.
   - Delegates to `process_payment_for_order( $cart, $payment_information )`.
2. **`WC_Payment_Gateway_WCPay::process_payment_for_order()`:**
   - Syncs customer details (`manage_customer_details_for_order()`) and handles zero-amount orders (skips intent creation unless saving a payment method).
   - Branches by flow: WooPay pre-created intents (`Get_Intention`), deferred intents such as confirmation tokens (`Create_Intention` then confirm), or standard checkout (`Create_And_Confirm_Intention`).
3. **`Request::send()`** (final): runs `apply_filters( $this->get_hook(), $this )`, calls `$this->api_client->send_request( $this )`, and formats the response.
4. **`WC_Payments_API_Client::request()`:** applies `wcpay_api_request_params`, adds a UUID `Idempotency-Key` on POST requests, applies `wcpay_api_request_headers`, retries up to 3 times (250ms exponential backoff, 70s timeout), delegates to `WC_Payments_Http::remote_request()` (Jetpack blog-token signing), applies `wcpay_api_request_response`, and validates errors via `check_response_for_errors()`.

### Link charge quirk

Stripe returns `payment_method_details.type = 'card'` (not `'link'`) in charge objects for Link payments because Link wraps a stored card. Do not rely on `charge.payment_method_details.type`; check `card.wallet.type === 'link'` via `WC_Payment_Gateway_WCPay::is_link_card_wallet()`, or check the saved token class (`WC_Payment_Token_WCPay_Link`).

## Refunds and dispute webhooks

- **Refunds (`WC_Payment_Gateway_WCPay::process_refund()`):** Validates the order and captured payment, fetches the charge ID via `$this->order_service->get_charge_id_for_order( $order )`, and sends `Refund_Charge` through the standard Request pipeline.
- **Dispute webhooks (`WC_Payments_Webhook_Processing_Service::process_webhook_dispute_closed()`):** Fetches the dispute summary via `$this->api_client->get_dispute_summary( $dispute_id )` inside a non-fatal `try/catch`, then calls `WC_Payments_Order_Service::mark_payment_dispute_closed()` (creates a refund capped at `$order->get_remaining_refund_amount()` on lost disputes; restores previous order status on won disputes). Calling `get_dispute_summary()` directly on the API client (without a Request class) is an accepted exception for this internal webhook-only GET endpoint.

## Frontend checkout (JS)

- **Blocks checkout (`client/checkout/blocks/payment-processor.js`):** `onPaymentSetup` validates Stripe Elements, creates the `PaymentMethod`, and passes `pm_xxx` in `meta.paymentMethodData['wcpay-payment-method']` via Store API; `onCheckoutSuccess` handles 3DS via `stripe.handleNextAction()` or `stripe.confirmCardPayment()`.
- **Express Checkout in Blocks (ECE) dual data path:** Bugs frequently come from these two paths drifting out of sync:
  1. *Registration data:* `isPaymentRequestEnabled` from `get_payment_method_data()` -> WC Blocks registry -> `getUPEConfig()`, controlling whether `registerExpressPaymentMethod()` runs.
  2. *Runtime data:* `wcpayExpressCheckoutParams` via `wp_localize_script()` in the Express Checkout Button Handler's `scripts()`, supplying `enabled_methods` for the current page context.
  Unlike the shortcode path (which skips script loading via `should_show_express_checkout_button()`), Blocks loads `WCPAY_BLOCKS_CHECKOUT` unconditionally via `WC_Payments_Blocks_Payment_Method::get_payment_method_script_handles()`, so visibility must be controlled via `canMakePayment` callbacks and `enabled_methods`.
  Location settings (since 10.4.0) use `express_checkout_{location}_methods` (such as `express_checkout_cart_methods`) with values `'payment_request'` (Apple Pay / Google Pay) and `'amazon_pay'`.
- **JS API client (`client/checkout/api/index.js`):** `WCPayAPI::confirmIntent( redirectUrl, shouldSavePaymentMethod, usedIsolatedCart )` passes `usedIsolatedCart` so a product-page express order using an isolated cart preserves the shopper's regular cart.

## Data transformations

- **Amounts:** `WC_Payments_Utils::prepare_amount( $amount, $currency )` converts decimal amounts to minor units and handles zero-decimal currencies (such as JPY).
- **Level 3 data (`Level3Service::get_data_from_order()`):** Stripe requires line items to sum to the exact intent amount. Small discrepancies get a `rounding-fix` line; larger gaps drop Level 3 data. A Level 3 rejection fails confirmation-token payments (Apple Pay, Google Pay, Amazon Pay) because they cannot be retried.

## Request modification hooks

| Hook | When | Class |
|------|------|-------|
| `wcpay_create_and_confirm_intent_request` | Before sending create+confirm intent | `Create_And_Confirm_Intention` |
| `wcpay_create_intent_request` | Before sending create intent | `Create_Intention` |
| `wcpay_get_intent_request` | Before sending get intent | `Get_Intention` |
| `wcpay_refund_charge_request` | Before sending refund | `Refund_Charge` |
| `wcpay_api_request_params` | Before building HTTP request | `WC_Payments_API_Client` |
| `wcpay_api_request_headers` | Before sending HTTP request | `WC_Payments_API_Client` |
| `wcpay_api_request_response` | After receiving HTTP response | `WC_Payments_API_Client` |

## Subscription payment method changes

Changing a subscription payment method produces a $0 order with two paths (see `trait-wc-payment-gateway-wcpay-subscriptions.php` and the zero-amount branch of `process_payment_for_order()`):
- **Saved token (`$save_payment_method_to_store = true`):** Skips the zero-amount shortcut, creates a SetupIntent, then calls `WC_Subscriptions_Change_Payment_Gateway::update_payment_method()`.
- **New payment method:** Frontend confirms the SetupIntent, then `update_order_status()` saves the token and updates the subscription.

Display logic is separate from the functional flow: order notes and `set_payment_method_title()` must handle each token type (CC, Link, Amazon Pay) explicitly.

## Stripe Elements appearance caching

Appearance objects are cached client-side in `localStorage` (`wcpay_appearance_<location>` for `checkout`, `blocks_checkout`, `bnpl_product_page`, `bnpl_cart_block`, `add_payment_method`).

- Cache entries validate against both `stylesCacheVersion` (MD5 of theme styles + plugin version passed via `wcpayConfig`) and the top document body's computed background/text colors (`pageColors`) so light/dark mode switches invalidate on next load.
- Known limit: a theme that recolors only the checkout panel while leaving `<body>` and `<html>` unchanged still hits the cached entry, even though the extractor reads the panel background first.
- Before caching, `dispatchAppearanceEvent()` fires the synchronous `wcpay_elements_appearance` `CustomEvent` so merchants can mutate `event.detail.appearance` in place (replaces the removed PHP `wcpay_elements_appearance` filter).
- Server-rendered order success pages (`includes/class-wc-payments-order-success-page.php`) swap dark-theme icons via `data-dark-src` on `<img>` tags and inline luminance detection in `wp_footer`.
- Key files: `client/utils/appearance-cache.js`, `client/checkout/classic/payment-processing.js`, `client/checkout/blocks/payment-elements.js`.

## Plugin initialization chain

`woocommerce-payments.php` -> `WC_Payments::init()` creates `WC_Payments_API_Client` (with `WC_Payments_Http`), instantiates one `WC_Payment_Gateway_WCPay` per payment method (card plus a split gateway per additional method), registers them via `woocommerce_payment_gateways` (card once; Link skipped), registers Blocks via `woocommerce_blocks_payment_method_type_registration`, and instantiates the core services.
