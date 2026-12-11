#!/usr/bin/env bash

echo "🎭 Running Playwright e2e performance tests in default headless mode, skipping @todo.";

PLAYWRIGHT_VERSION=$(cd tests/e2e && node -p "require('@playwright/test/package.json').version") || exit 1
export PLAYWRIGHT_VERSION

docker compose -f ./tests/e2e/docker-compose.yml run --rm -it --service-ports playwright \
	tests/e2e/node_modules/.bin/playwright test --config=tests/e2e/playwright.performance.config.ts --grep-invert @todo "$@"
