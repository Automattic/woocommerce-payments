---
name: e2e-testing
description: Run or debug WooPayments Playwright E2E tests and set up its local E2E environment. Use when an E2E check is requested or needed for the affected flow, not for every code change.
metadata:
  version: "1.0.0"
---

# WooPayments E2E testing

Run Playwright E2E tests against a local WordPress Docker site with Stripe test transactions. For full environment-variable setup and release-gate policy (including why page-load smoke specs and Subscriptions specs exist), read `tests/e2e/README.md`.

Choose the smallest relevant scenario and inspect the current environment before running setup or rebuilding. A request to test does not authorize resetting data or stopping unrelated containers.

## Quick reference

| Task | Command |
|---|---|
| First-time setup | `bin/setup-e2e-local.sh && pnpm run build:client && pnpm run test:e2e-setup` |
| Run one spec | `pnpm run test:e2e tests/e2e/specs/wcpay/merchant/file.spec.ts` |
| Filter by test name | `pnpm run test:e2e <spec> -g "test name"` |
| Interactive UI mode | `pnpm run test:e2e-ui <spec>` (open `http://localhost:8077`) |
| Start / stop containers | `pnpm run test:e2e-up` / `pnpm run test:e2e-down` |
| View HTML report | `tests/e2e/node_modules/.bin/playwright show-report` |
| View failure trace | `tests/e2e/node_modules/.bin/playwright show-trace tests/e2e/test-results/<dir>/trace.zip` |

**E2E ports and containers:** WordPress `:8084` (`wcp_e2e_wordpress`, `admin` / `password`), MySQL `:5698` (`wcp_e2e_mysql`), phpMyAdmin `:8085` (`wcp_e2e_phpmyadmin`), Transact Server `:8088` (`transact_platform_server_wordpress_e2e`), Playwright UI `:8077`.

## Agent verification workflow

1. Check Docker (`docker info`) and running containers (`docker ps`). Start an already-configured environment with `pnpm run test:e2e-up`; run `pnpm run test:e2e-setup` only if E2E has never been provisioned.
2. Confirm `dist/` matches the revision under test; run `pnpm run build:client` only if assets are missing or stale.
3. Inspect the candidate spec and run the smallest scenario that exercises the changed behavior (including failure paths). Broaden to a directory or full suite only when requested or when shared behavior requires it.
4. Stop once the relevant checks pass. If setup or an integration blocks a check, report the blocker and what remains unverified instead of substituting an unrelated passing suite.

### Feature to spec mapping

| Feature area | Specs under `tests/e2e/specs/` |
|---|---|
| Deposits / payouts | `wcpay/merchant/merchant-admin-deposits.spec.ts` |
| Transactions | `wcpay/merchant/merchant-admin-transactions.spec.ts` |
| Disputes | `wcpay/merchant/merchant-admin-disputes.spec.ts`, `merchant-disputes-*.spec.ts` |
| Orders & refunds | `wcpay/merchant/merchant-orders-*.spec.ts` |
| Multi-currency | `wcpay/merchant/multi-currency*.spec.ts`, `merchant-orders-multi-currency.spec.ts` |
| Payment settings | `wcpay/merchant/merchant-payment-settings-*.spec.ts` |
| Checkout (shortcode) | `wcpay/shopper/shopper-checkout-*.spec.ts` |
| Checkout (blocks) | `wcpay/shopper/` specs tagged `@blocks` |
| Saved cards | `wcpay/shopper/shopper-saved-card*.spec.ts` |
| WooPay | `wcpay/merchant/woopay-setup.spec.ts`, `wcpay/shopper/shopper-woopay*.spec.ts` |
| Subscriptions | `subscriptions/merchant/`, `subscriptions/shopper/` |

## Setup gotchas (local server mode)

- **`bin/setup-e2e-local.sh`** auto-detects Stripe keys from Transact `local/secrets.php` and account ID from dev Docker (`pnpm run up`). Pass `--server-path <path>`, `--live`, or `--with-subscriptions` as needed.
- **Missing `server/` or `missioncontrol/` in local Transact clone ("Critical error" on server startup):** Those dirs are gitignored in Transact. Rsync them from your local Transact checkout into `tests/e2e/deps/transact-platform-server-e2e/`.
- **Missing `vendor/autoload.php` in dev tools:** Run `composer install --no-dev --no-interaction` inside `tests/e2e/deps/wcp-dev-tools-e2e/`.
- **Linux `host.docker.internal` missing:** Add `tests/e2e/docker-compose.override.yml` setting `BASE_URL=http://localhost:8084` on the `playwright` service.
- **Port 8084 in use / "Already linked" error:** Inspect with `docker ps` and reuse or fix config; `pnpm run test:e2e-reset` and `pnpm run test:e2e-cleanup` delete volumes/deps and require explicit authorization before running.

## Debugging failures

- Check failure screenshots and traces under `tests/e2e/test-results/`.
- Inspect container logs: `docker logs wcp_e2e_wordpress --tail 50`, `docker logs transact_platform_server_wordpress_e2e --tail 50`, `docker logs wcp_e2e_mysql --tail 50`.
- Visit `http://localhost:8084/wp-admin/` (`admin` / `password`) directly while containers are up, or run `pnpm run test:e2e-ui <spec>`.

## Writing E2E tests

- Use `getMerchant( browser )` / `getShopper( browser )` from `tests/e2e/utils/helpers` (cached auth in `tests/e2e/.auth/`).
- Prefer user-facing locators (`getByRole`, `getByLabel`, `getByText`), falling back to `getByTestId` before CSS selectors.
- Tests run sequentially (`workers: 1`, 120s test timeout, 20s expect timeout); avoid breaking shared state for later tests.
- Test cards live in `tests/e2e/config/default.ts`.
