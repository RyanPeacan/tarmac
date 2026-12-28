#!/usr/bin/env bash
# Puts the code that is checked out into use, as described in docs/deploy.md.
# Set PHP to use another PHP than the one in PATH.
set -Eeuo pipefail

cd "$(dirname "$0")/.."

PHP=$(command -v "${PHP:-php}")
PATH=$(dirname "$PHP"):$PATH

trap 'echo "Deploy stopped at: $BASH_COMMAND" >&2; echo "The site stays in maintenance mode. Fix the problem and run bin/deploy.sh again." >&2' ERR

echo "Deploying $(git rev-parse --short HEAD)"

# This can only fail before the first deploy, or after one that broke off.
"$PHP" artisan down --retry=30 || true

# Cached settings of the old version can keep the new one from starting.
rm -f bootstrap/cache/*.php

"$PHP" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction --no-progress
npm ci --no-audit --no-fund
npm run build
"$PHP" artisan migrate --force
"$PHP" artisan optimize
"$PHP" artisan queue:restart
"$PHP" artisan up

echo "Deployed $(git rev-parse --short HEAD)"
