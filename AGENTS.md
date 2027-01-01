# WooPayments agent guide

WooPayments is a WordPress/WooCommerce payment plugin (PHP backend + React/TypeScript client). Use **WooPayments** in user-facing copy; keep the `woocommerce-payments` slug, text domain, and existing public symbols for compatibility. Read version requirements from `woocommerce-payments.php` and `package.json`.

## Reference map

Read the matching guide before working in an area. They are not loaded automatically.

| Task | Guide |
|---|---|
| PHP, checkout, server requests, hooks, performance, Abilities, ExPlat/Tracks | [docs/contributing/architecture.md](docs/contributing/architecture.md) |
| Compact lint/test flags, changelog rules, pnpm supply-chain guards, Playground fixtures, PRs, worktrees | [docs/contributing/development.md](docs/contributing/development.md) |
| Public signatures, hooks, overrides, handles, options/meta, migrations, multisite, install layout | [docs/contributing/compatibility.md](docs/contributing/compatibility.md) |
| PHPUnit / Jest patterns, test helpers, assertion and snapshot rules, PHPCS suppressions | [docs/contributing/testing.md](docs/contributing/testing.md) |
| UI with `@wordpress/ui`, `@wordpress/components`, or `@wordpress/theme` | [docs/contributing/design-system.md](docs/contributing/design-system.md) |
| E2E setup, execution, or debugging | [.agents/skills/e2e-testing/SKILL.md](.agents/skills/e2e-testing/SKILL.md) and [tests/README.md](tests/README.md) |
| Checking a change in a browser on the dev site | [.agents/skills/browse/SKILL.md](.agents/skills/browse/SKILL.md) |

Subsystem deep-dives (payment flow, payment-method lifecycle, mode system, capital flow, dispute evidence, multi-currency cache mode) live in `docs/architecture/` and are indexed in [docs/contributing/architecture.md](docs/contributing/architecture.md#deep-dive-references).

## Quick commands

```bash
pnpm run test:php -- --filter 'TestClass::test_method'            # PHPUnit in Docker
pnpm run test:js -- path/to/file.test.tsx                         # Jest (single file)
vendor/bin/phpcs --standard=phpcs.xml.dist -q <files>             # PHPCS
vendor/bin/phpstan analyse --error-format=raw --no-progress --memory-limit=2G <files>
pnpm run lint:js                                                  # ESLint + TypeScript
pnpm run watch                                                    # Rebuild JS for local testing
```

## Non-negotiable boundaries

- **Payment layers:** Checkout JS -> gateway -> typed Request classes (`includes/core/server/request/`) -> API client -> HTTP/Jetpack -> server -> Stripe. Gateway and feature code must use typed Requests; never modify `WC_Payments_Http` directly.
- **PHP placement & syntax:** Search both `src/` and `includes/`. New PHP goes in `src/` (PSR-4 + DI + tests) unless extending legacy code in `includes/` or adding migrations in `includes/migrations/`. Never add `declare(strict_types=1)` in `includes/`; import or qualify global classes in namespaced `includes/` files and run PHPStan.
- **Per-request performance:** Never run direct DB queries, meta JOINs, or API calls on `admin_init`, `init`, `wp_loaded`, or `shutdown` (including `NoteTraits::can_be_added()`). Remove side-effect hooks before bulk order status changes.
- **Backward compatibility:** Treat externally consumed symbols, hooks, overrides, handles, REST/Abilities, and options/meta as public contracts even under `WCPay\Internal`. Prefer additive changes and `@deprecated` over renaming/removing, guard global state in REST/cron/CLI/webhook contexts, and state BC and multisite impact in PRs.
- **Keep plugin data on delete:** Never add `uninstall.php`, `register_uninstall_hook()`, or deletion cleanup for settings, account data, or customer IDs.
- **UI:** Reuse WooPayments/WooCommerce and WordPress Design System components/tokens before building custom UI; prefer TypeScript and `@wordpress/data` for shared state.
- **Verification & local env:** Exercise the changed behavior with focused assertions (no new whole-component snapshots; use `test.each` / `@dataProvider` for repeated cases; literals on the assert side). Check `.env` for the WP port (default login `admin` / `admin`; never reset it unless asked). Use `pnpm run browse` for manual browser checks. Never remove a worktree that is your CWD; clean up only session-owned resources.
- **Git & PRs:** Base PRs on `develop` (`trunk` is the release branch). Verify the branch did not belong to a merged PR before pushing (`git push origin HEAD`; pull with rebase). Add a changelog entry with `pnpm run changelog:add` (empty `--entry="" --comment="..."` for CI, dev-only deps, docs, or unreleased fixes; test-only changes keep visible text). Fill out `.github/PULL_REQUEST_TEMPLATE.md` and open PRs in **draft mode**; add `pr: needs review` and reviewers only after manual testing and when asked.
