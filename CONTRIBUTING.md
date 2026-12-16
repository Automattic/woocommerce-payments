# Contributing to WooCommerce Payments

We follow the [WooCommerce contribution guidelines](https://github.com/woocommerce/woocommerce/blob/trunk/.github/CONTRIBUTING.md#coding-guidelines).

## Setting up linting

To set up linting, first [install composer](https://getcomposer.org/doc/00-intro.md#globally) globally.

Then, enter the plugin directory, and run

```
$ composer install
```

Once it's done, you can run PHPCS from the command line, like this:

```
$ ./vendor/bin/phpcs woocommerce-payments.php
```

You can also set up linting hints in your editor. Here are some useful instructions for [VS Code](https://marketplace.visualstudio.com/items?itemName=ikappas.phpcs), [Atom](https://atom.io/packages/linter-phpcs), and [PhpStorm](https://hackernoon.com/how-to-setup-php-code-sniffer-in-phpstorm-d8ad7fc0cc08).

## Running the tests

WooPayments has several test suites. Once your [Docker environment](docker/README.md) is running:

```bash
pnpm test          # Run JS and PHP unit tests
pnpm run test:js   # JavaScript unit tests only
pnpm run test:php  # PHP unit tests only
```

See the [tests README](tests/README.md) for an overview of all suites, and the per-suite guides for setup and details: [PHP unit](tests/unit/README.md), [JavaScript unit](tests/js/README.md), [E2E](tests/e2e/README.md), and [QIT](tests/qit/README.md).

## Development

After cloning the repo, install dependencies using `pnpm install`. You can build the files using one of these pnpm scripts:

- `$ pnpm run build:client`: Build a production version
- `$ pnpm run watch`: Build a development version, and watch for file changes
- `$ pnpm run hmr`: Instantiate a webpack server with HMR in development mode. Requires WordPress +6.0. If you see errors trying to connect to the HMR server, try trusting the generated SSL certificate.

When enqueuing the app JavaScript, `wordpress` and `woocommerce` dependencies are handled by `@wordpress/dependency-extraction-webpack-plugin`. WordPress dependencies don't need to be added manually anywhere, including the `$deps` parameter in `wp_enqueue_script` or in `webpack.config`.

We add each package as a dev dependency in `package.json`, though, since it enables auto-completion in our IDEs.

Dependencies not handled by `@wordpress/dependency-extraction-webpack-plugin` should be handled in `webpack.config` using the functions `requestToExternal` and `requestToHandle`, for example:

```
new WordPressExternalDependenciesPlugin( {
    requestToExternal( request ) {
        if (  request === '@woocommerce/components'  ) {
            return [ 'wc', 'components' ];
        }
    },
    requestToHandle( request ) {
        if ( request === '@woocommerce/components' ) {
            return 'wc-components';
        }
    },
} ),
```

When running webpack `index.asset.php` will be created, listing all the needed dependencies. More info can be found here: https://wordpress.org/gutenberg/handbook/designers-developers/developers/packages/packages-dependency-extraction-webpack-plugin/.

## Changelog entries

In order to add a changelog entry, please run following command (it'll guide you with necessary steps): `pnpm run changelog`.

Types of changes:

- Add: new features, endpoints, UI elements and pages.
- Update: changes in features, endpoints, UI elements and pages.
- Fix: bug-fixes.
- Dev:
  - dev tools and dev experience changes (non-functional).
  - WP/WC/PHP versions bumps.
  - dependency versions bumps.
  - PHP notices/warnings fixes.

What to mention:

Ideally, all merged PRs should be reflected in the changelog. A special case is functionality hidden behind feature flags: such features should be mentioned when released.
The entry should clarify which project or which core component is affected and a brief summary of changes.

Leave the entry empty, with a comment that says what changed, when no one using or extending the plugin could notice the change: CI workflows and actions, dev-only dependency bumps (`require-dev`, `devDependencies`, the QIT test package), agent instructions and contributor docs, the REST API docs site, and fixes or reverts of changes that have not shipped yet. Choose `patch`, leave the entry empty and add the comment when asked; non-interactively, run `pnpm run changelog:add --type=dev --entry="" --comment="<what changed>"`. Test-only changes (PHPUnit, Jest, E2E) still get a visible `Dev` entry.

## Docker Local Setup

Docker can be used to setup a local development environment:

* Ensure Docker is installed ([Docker Desktop](https://www.docker.com/products/docker-desktop) is a good option for developers)
* Follow the steps above in the Development section to build the project's JavaScript
* Start WordPress and run setup: `pnpm run up:recreate` (auto-starts infrastructure if needed)
* The fully configured site can now be accessed at `http://localhost:<PORT>/wp-admin/` (check `.env` for your port, default is 8082)
* The prompt to run the setup wizard can be dismissed unless there is something specific you would like to configure

To shutdown:

* Use `pnpm run down` to stop this worktree's WordPress container
* Use `pnpm run infra:down` to stop shared infrastructure (database, phpMyAdmin)
* The state of the environment will be persisted in `docker/data` (database) and shared Docker volumes (plugins, themes, uploads, mu-plugins). To restart the environment simply run `pnpm run up` again. To start completely fresh, delete `docker/data` and remove the shared volumes:
  ```bash
  docker volume rm wcpay-plugins wcpay-themes wcpay-uploads wcpay-mu-plugins
  ```
  Then re-run `pnpm run up:recreate`.

For more details, including git worktree support, see [docker/README.md](docker/README.md).

IDE setup:

* The WordPress container has xdebug configured. For path mappings, PHP include paths, and other IDE configuration, see [docker/README.md](docker/README.md#ide-setup-for-xdebug).
