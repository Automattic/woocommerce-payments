# Stripe Capital flow

How Stripe Capital loan offers reach a WooPayments merchant, how they are accepted, and how the Capital Loans admin page becomes available. Read this when working on `Get_Account_Capital_Link`, `WC_REST_Payments_Capital_Controller`, `client/capital/`, or the `wcpay-loan-offer` query param.

## Key fact: no in-plugin accept UI

WooPayments does not render an "accept offer" screen. Acceptance happens on a **Stripe-hosted dashboard page**. The plugin only generates the hosted link via Transact, redirects the merchant there, and displays the loan after funds are disbursed. Searching the React codebase for an accept-offer component turns up nothing because none exists.

## Entry points

1. **Inbox loan-offer note (production):** Transact triggers an admin inbox note linking to `/wp-admin/admin.php?page=wc-admin&wcpay-loan-offer`.
2. **`?wcpay-loan-offer` query param (also used for testing):** Any admin-authenticated wp-admin visit with `wcpay-loan-offer` is handled in `WC_Payments_Account` -> `WC_Payments_Redirect_Service::redirect_to_capital_view_offer_page()`, which sends `Get_Account_Capital_Link` (`POST /wcpay/accounts/capital_links`, `type: 'capital_financing_offer'` or `'capital_financing_reporting'`) and 302-redirects to the returned Stripe-hosted URL.

## Two-step acceptance on Stripe

On the Stripe-hosted page there are two distinct steps:
1. **Accept** the offer.
2. **Disburse funds.**

Only disbursement flips `financing_summary.status` to `active` upstream. Clicking Accept without disbursing leaves `has_active_loan` false and the Capital Loans page unregistered.

## Capital Loans admin page gate

`WC_Payments_Admin` registers the `wc-payments-capital` child page (`/payments/loans`) only when `$this->account->get_capital()['has_previous_loans']` is true.

When `has_previous_loans` is false, visiting `/payments/loans` directly produces WordPress's generic **"Sorry, you are not allowed to access this page"** error. That is a missing route, not a user-role or capability failure; check cached account data rather than permissions.

`$this->account->get_capital()` returns:
```php
[
    'has_active_loan'    => true|false,
    'has_previous_loans' => true|false,
    'loans'              => [ ... ],
]
```

## Account data cache is authoritative and sticky

Capital flags come from the `wcpay_account_data` transient populated from Transact -> Stripe. The cache does not refresh automatically after a Stripe-side accept, disburse, or repayment. TTL is set in `Database_Cache::get_ttl()` (`includes/class-database-cache.php`): 2 hours for admin requests, 24 hours for non-admin requests, with progressive backoff on failure (2/5/10/15 min).

Invalidate and inspect in Docker:
```bash
docker compose exec -u www-data wordpress wp --path=/var/www/html \
    transient delete wcpay_account_data

docker compose exec -T -u www-data wordpress wp --path=/var/www/html \
    eval 'print_r( \WC_Payments::get_account_service()->get_capital() );'
```

Revisit any WooPayments admin page after deleting the transient to repopulate the cache.

## Loan data surfaces

| Layer | Where |
|---|---|
| REST API (`payments/capital`) | `includes/admin/class-wc-rest-payments-capital-controller.php` (`active_loan_summary`, `loans`) |
| React data store | `client/data/capital/hooks.ts` (`useLoans`, `useActiveLoanSummary`) and `resolvers.ts` |
| Active loan UI | `client/capital/` (gated on `account['capital']['has_active_loan']`) |
| Loan approved inbox note | `includes/notes/class-wc-payments-notes-loan-approved.php` (`woocommerce_payments_account_refreshed`) |

## Local testing flow

1. Create an offer in Stripe Dashboard for your connected test account (`acct_...`; starts in `in_review`).
2. While logged into wp-admin, visit `http://localhost:<PORT>/wp-admin/admin.php?page=wc-admin&wcpay-loan-offer`.
3. On Stripe's hosted page, **accept** the offer and **disburse funds**.
4. Delete the `wcpay_account_data` transient (required).
5. Reload wp-admin: **Payments -> Capital Loans** appears and `/payments/loans` renders the loan.

## Common failure modes

| Symptom | Cause | Fix |
|---|---|---|
| "Sorry, you are not allowed to access this page" at `/payments/loans` | Menu not registered because `has_previous_loans` is false in cache | Delete `wcpay_account_data` transient and reload |
| `has_active_loan` stays false after Accept | Funds not disbursed on Stripe's page | Complete the Disburse funds step |
| Redirect to `/payments/overview?wcpay-loan-offer-error=1` | `Get_Account_Capital_Link` threw an exception | Inspect Transact logs for `accounts/capital_links` |
