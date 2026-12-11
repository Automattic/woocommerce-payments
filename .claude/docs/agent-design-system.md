# WordPress Design System

**Last updated:** 2026-12-11

Read this before you build or review UI with `@wordpress/ui`, `@wordpress/components` or `@wordpress/theme`. It points to the maintained sources. Do not copy their content into this repository.

## Sources

### Design System MCP server

The `wordpress-design-system` MCP server (`@wordpress/design-system-mcp`) returns the recommended components, patterns and design tokens. Add it to your agent's MCP configuration. Its [README](https://github.com/WordPress/gutenberg/blob/trunk/packages/design-system-mcp/README.md) gives the setup command or file for each client it supports. Clients that read an `mcpServers` JSON object take this entry:

```json
{
	"mcpServers": {
		"wordpress-design-system": {
			"command": "npx",
			"args": [
				"-y",
				"--ignore-scripts",
				"--min-release-age=2",
				"@wordpress/design-system-mcp@latest"
			]
		}
	}
}
```

When you build a flow, call `get_patterns` first, then `get_pattern_details` for the pattern that fits. Then use `get_components`, `get_component_details` and `get_design_tokens`.

### Gutenberg agent skills

Read these skills live from Gutenberg trunk. Do not copy them.

| Task | Skill |
|---|---|
| Building UI | `design-system-ui-composition` |
| Reviewing UI | `design-system-ui-review` |
| Error messages, notices, destructive actions, or code that reads REST data | `defensive-data-design` |

```bash
gh api repos/WordPress/gutenberg/contents/.agents/skills/<name>/SKILL.md -H 'Accept: application/vnd.github.raw'
```

The skills use relative links. Resolve them against the same trunk tree. For example, `../../../docs/contributors/design/design-system-packages.md` is `docs/contributors/design/design-system-packages.md`:

```bash
gh api repos/WordPress/gutenberg/contents/docs/contributors/design/design-system-packages.md -H 'Accept: application/vnd.github.raw'
```

In an agent sandbox that blocks network access, `gh api` can need approval.

## Which source answers what

This follows "Check the target version" in Gutenberg's `design-system-packages.md`.

| Question | Source |
|---|---|
| Which component or pattern is recommended now | The MCP server and the [Storybook](https://wordpress.github.io/gutenberg/). They give current guidance. The Storybook is built from Gutenberg `trunk`, which can be ahead of the latest release. Neither shows what our installed version exports. |
| What a bundled package exports in our version | The installed package in `node_modules`: its types and README. For its changelog, use its `CHANGELOG.md`. If the package ships none, as `@wordpress/ui` does not, read `https://github.com/WordPress/gutenberg/blob/<gitHead>/packages/<name>/CHANGELOG.md`, with `gitHead` from the installed `package.json`. |
| What an externalized package provides at runtime | The WordPress version that loads the screen. The installed package proves only the types. |
| Fallback | The public READMEs of [`@wordpress/ui`](https://github.com/WordPress/gutenberg/blob/trunk/packages/ui/README.md), [`@wordpress/components`](https://github.com/WordPress/gutenberg/blob/trunk/packages/components/README.md) and [`@wordpress/theme`](https://github.com/WordPress/gutenberg/blob/trunk/packages/theme/README.md), and [`packages/theme/docs/tokens.md`](https://github.com/WordPress/gutenberg/blob/trunk/packages/theme/docs/tokens.md). |

## Repository facts

- Two builds bundle `@wordpress/ui`: the main webpack build, which writes `dist/settings-screen.js`, and the script modules in `webpack/modules.js` (see its `BUNDLED` list). `package.json` sets the version of our direct dependency. Other dependencies, such as `@wordpress/admin-ui` and `dataviews-settings-screen`, bring their own copies. Run `pnpm why @wordpress/ui` to list them.
- Both builds take `@wordpress/components` and `@wordpress/theme` from WordPress at runtime (the `wp-components` and `wp-theme` scripts). Check them against the WordPress version that the screen needs.
- Code that the classic settings page loads must not import `@wordpress/ui`. A shared classic component gets new-screen behavior through a React context that only the settings screen provides. `PaymentMethodItemSettingsScreenContext` in `client/components/payment-method-item/settings-screen-context.ts` is the example: the screen passes its `@wordpress/ui` checkbox to the classic payment method rows through it.
