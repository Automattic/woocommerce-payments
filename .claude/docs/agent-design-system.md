# WordPress Design System

**Last updated:** 2026-12-17

Read this before you build or review UI with `@wordpress/ui`, `@wordpress/components` or `@wordpress/theme`. It points to the maintained sources. Do not copy their content into this repository.

## Order of sources

Use the first source available in the current session, then verify exports against our installed packages:

1. **`wordpress-design-system` MCP server** for current patterns, components and design tokens.
2. **Gutenberg agent skills via `gh api`** for composition, review and defensive-data guidance.
3. **Installed `node_modules` types and READMEs** (check `package.json` first and read only direct dependencies under `node_modules/@wordpress/<name>`, not transitive copies under `node_modules/.pnpm/`).

### Design System MCP server

If the `wordpress-design-system` MCP server (`@wordpress/design-system-mcp`) is connected, check which tools it exposes in this session:

- When building a flow and `get_patterns` / `get_pattern_details` are available, call them first to check whether a pattern fits.
- Use `get_components`, `get_component_details` and `get_design_tokens` for component props, examples and `--wpds-*` tokens.

If the server is not configured and the user wants to enable it, point them to the [@wordpress/design-system-mcp README](https://github.com/WordPress/gutenberg/blob/trunk/packages/design-system-mcp/README.md).

### Gutenberg agent skills

Read these skills live from Gutenberg `trunk` rather than copying them into this repo:

| Task | Skill |
|---|---|
| Building UI | `design-system-ui-composition` |
| Reviewing UI | `design-system-ui-review` |
| Error messages, notices, destructive actions, or code that reads REST data | `defensive-data-design` |

```bash
gh api repos/WordPress/gutenberg/contents/.agents/skills/<name>/SKILL.md -H 'Accept: application/vnd.github.raw'
```

The skills use relative links. Resolve them against the same `trunk` tree. For example, `../../../docs/contributors/design/design-system-packages.md` is `docs/contributors/design/design-system-packages.md`:

```bash
gh api repos/WordPress/gutenberg/contents/docs/contributors/design/design-system-packages.md -H 'Accept: application/vnd.github.raw'
```

If a skill path returns 404, list `repos/WordPress/gutenberg/contents/.agents/skills` to find its current name.

## Which source answers what

This follows "Check the target version" in Gutenberg's `design-system-packages.md`.

| Question | Source |
|---|---|
| Which component or pattern is recommended now | The MCP server and the [Storybook](https://wordpress.github.io/gutenberg/). They give current guidance. The Storybook is built from Gutenberg `trunk`, which can be ahead of the latest release. Neither shows what our installed version exports. |
| What a bundled package exports in our version | The installed package in `node_modules`: its types and README. For its changelog, use its `CHANGELOG.md`. If the package ships none, as `@wordpress/ui` does not, read `https://github.com/WordPress/gutenberg/blob/<gitHead>/packages/<name>/CHANGELOG.md`, with `gitHead` from the installed `package.json`. |
| What an externalized package provides at runtime | The minimum WordPress version that can actually load the screen (bound by WooCommerce Core's L-1 WordPress support for our `WC requires at least`, or higher if the screen itself is version-gated, rather than `Requires at least` in `woocommerce-payments.php`). The installed package proves only the types. |
| Fallback | The public READMEs of [`@wordpress/ui`](https://github.com/WordPress/gutenberg/blob/trunk/packages/ui/README.md), [`@wordpress/components`](https://github.com/WordPress/gutenberg/blob/trunk/packages/components/README.md) and [`@wordpress/theme`](https://github.com/WordPress/gutenberg/blob/trunk/packages/theme/README.md), and [`packages/theme/docs/tokens.md`](https://github.com/WordPress/gutenberg/blob/trunk/packages/theme/docs/tokens.md). |
