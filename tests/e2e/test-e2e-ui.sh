#!/usr/bin/env bash

echo "🎭 Running Playwright e2e tests in interactive UI mode.";
echo "";
echo "Open http://localhost:8077 in your browser to see the UI.";

docker compose -f ./tests/e2e/docker-compose.yml run --rm -it --service-ports playwright \
	tests/e2e/node_modules/.bin/playwright test --config=tests/e2e/playwright.config.ts --ui --ui-host=0.0.0.0 --ui-port=8077 "$@"
