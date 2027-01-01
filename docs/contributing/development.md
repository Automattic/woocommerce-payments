# Development and delivery

Read the sections relevant to the current task. For general setup, Docker, Jurassic Tube tunnels, and test-suite commands, see [README.md](../../README.md), [CONTRIBUTING.md](../../CONTRIBUTING.md), [docker/README.md](../../docker/README.md), and [tests/README.md](../../tests/README.md).

## Compact tool output

Prefer per-file runs over full-suite runs when iterating:

```bash
# Workers crash at PHP's default 128M memory_limit.
vendor/bin/phpstan analyse --error-format=raw --no-progress --memory-limit=2G <files>

vendor/bin/phpcs --standard=phpcs.xml.dist -q <files>

pnpm run test:php -- --filter 'TestClassName::test_method_name'
pnpm run test:js -- path/to/file.test.tsx
```

PHPUnit 9.6 has no `--no-progress` flag.

## Changelog

```bash
pnpm run changelog                   # Interactive
pnpm run changelog:add --type=fix --entry="Fixed a bug"
pnpm run changelog:add --type=add --entry="Added feature" --significance=minor
pnpm run changelog:add --type=dev --entry="" --comment="CI only: run QIT E2E every six hours."
```

Types: `add`, `fix`, `update`, `dev`. Significances: `patch` (default), `minor`, `major`. Entries go in `changelog/`.

Leave the entry empty, with a comment that says what changed, when no one using or extending the plugin could notice the change. The release changelog then skips it. This applies to:
- CI workflows and actions.
- Dev-only dependency bumps: `require-dev`, `devDependencies`, and the QIT test package.
- Agent instructions, contributor docs, and the REST API docs site.
- A fix or revert of a change that has not shipped yet.

Everything else gets visible text, including test-only changes (PHPUnit, Jest, E2E) as `dev` and runtime dependency bumps. An empty entry needs `patch` significance and a comment. When editing a file by hand, put `Comment:` in the header directly under `Type:`; any line after the blank line is entry text and ships.

## Dependencies & supply-chain cooldown

All pnpm settings live in `pnpm-workspace.yaml` (since pnpm 11, the `package.json` `pnpm` field and non-auth `.npmrc` settings are no longer read). Three supply-chain guards are enabled:

- **`minimumReleaseAge: 1440`:** pnpm will not resolve an npm version until it is 1 day old. It gates resolution (`pnpm add`/`update`, lockfile regeneration); on pnpm >= 11.1.3 `pnpm install --frozen-lockfile` also re-validates existing lockfile entries and aborts on a too-young pin (`ERR_PNPM_MINIMUM_RELEASE_AGE_VIOLATION`). Dependabot's 7-day cooldown keeps its PRs clear of this.
- **`blockExoticSubdeps: true`:** Transitive dependencies must resolve from the registry; a transitive git/tarball URL fails the install.
- **`allowBuilds`:** Build-script allowlist (`strictDepBuilds` is on by default, so a dependency whose install script is not listed fails install). List a package as `true` to let it build, `false` to silence it.

After updating `pnpm-lock.yaml`, check `rg -n 'tarball:' pnpm-lock.yaml`. Remove explicit `registry.npmjs.org` tarball URLs from registry packages while keeping their integrity hashes. Those URLs make pnpm reject frozen installs through a different registry with `ERR_PNPM_TARBALL_URL_MISMATCH`. Run `pnpm install --frozen-lockfile` with a non-default registry when such URLs were present. The JS linting job fails while any remain, including on Dependabot PRs: strip the URLs on the PR branch before merging.

**Urgent security bump through the cooldown:** Add the package to `minimumReleaseAgeExclude` in `pnpm-workspace.yaml` (bare name or exact `pkg@version`), or run `pnpm audit --fix`, which auto-exempts advisory-patched versions. Remove the exclude once the version ages past the window.

## Playground PR previews

Each PR's "Test the build" comment links to WordPress Playground previews: an unconnected store, and one that simulates a connected store by answering server requests from fixture files. A third mode reuses a pasted sandbox connection locally. When a change alters what an admin screen reads from the server, update the matching fixture in the same PR. See [dev/playground/README.md](../../dev/playground/README.md).

## Git workflow and PRs

- **PR base:** `develop` | **Release branch:** `trunk`. Husky manages git hooks.
- **Before pushing:** Verify the current branch does not belong to a merged PR:
  ```bash
  gh pr list --head "$(git branch --show-current)" --state merged --json number --jq length
  ```
  If non-zero, create a new branch off `develop` instead.
- **Before creating a PR:** Commit a changelog entry (see [Changelog](#changelog)), fill out `.github/PULL_REQUEST_TEMPLATE.md`, and open in draft mode (`gh pr create --draft`).
- **After creating a PR:** Ask the author to review the description and testing instructions, then manually test. Add `pr: needs review` and reviewers only after manual testing and only when explicitly requested.

## Git worktrees and local environment

For Docker and Jurassic Tube setup, see [docker/README.md](../../docker/README.md). Local WordPress admin credentials are `admin` / `admin`; do not reset the local admin password unless explicitly requested.

- **Never remove a worktree that is your current working directory.** Removing the CWD breaks all subsequent commands in that shell.
- If you start a worktree's dev site, run `pnpm run worktree:cleanup` in that worktree before handing work back or returning from a subagent. It stops and removes that worktree's WordPress container, drops its test database, and removes its `.env` while leaving shared infrastructure, volumes, and the Docker image alone.
- Remove a worktree's Docker image only if confirmed unused and owned by the current session. `pnpm run worktree:status` flags orphan containers with no matching worktree, which does not establish ownership on its own; do not remove them unless ownership is clear.
- Safe removal sequence: run `pnpm run worktree:cleanup` inside the worktree -> `cd` to the main clone -> `git worktree remove <path>` -> `git worktree prune`.
- `git checkout main` fails inside a worktree when that branch is checked out elsewhere; merge from the main clone with `git -C /path/to/main/repo merge <branch>`.

## Disk usage and cleanup

Clean up only resources created in the current session (temporary containers, background processes, generated files). Leave pre-existing resources untouched unless explicitly authorized.

When disk space is low or a command fails with `ENOSPC`, inspect read-only before retrying:

```bash
df -h .
du -sh node_modules       # apparent size; pnpm hard links shrink reclaimable space
git worktree list
docker system df
docker ps -a
pnpm run worktree:status
```

Report cleanup candidates and ask before touching anything outside the current session. Never run blanket cleanup such as `docker system prune -a --volumes` or delete `node_modules` automatically.
