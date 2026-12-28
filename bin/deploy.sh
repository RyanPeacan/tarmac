#!/usr/bin/env bash
# Puts the code that is checked out into use, as described in docs/deploy.md.
# Set PHP to use another PHP than the one in PATH.
set -Eeuo pipefail

cd "$(dirname "$0")/.."

PHP=$(command -v "${PHP:-php}")
PATH=$(dirname "$PHP"):$PATH

stopped() {
    echo "Deploy stopped at: $1" >&2
    if [ -f storage/framework/down ]; then
        echo "The site stays in maintenance mode. Fix the problem and run bin/deploy.sh again." >&2
    fi
}
trap 'stopped "$BASH_COMMAND"' ERR

if [ -z "${APP_KEY:-}" ] && ! grep -qsE '^APP_KEY="?[^"]' .env; then
    echo "There is no APP_KEY in .env yet. Follow step 3 of docs/deploy.md first." >&2
    exit 1
fi

echo "Deploying $(git rev-parse --short HEAD)"

if ! "$PHP" artisan down --retry=30; then
    echo "Maintenance mode didn't go on, so visitors can see errors until this is done." >&2
fi

"$PHP" "$(command -v composer)" install --no-dev --optimize-autoloader --no-interaction --no-progress
npm ci --no-audit --no-fund
npm run build
"$PHP" artisan migrate --force
"$PHP" artisan optimize
"$PHP" artisan queue:restart
"$PHP" artisan up

echo "Deployed $(git rev-parse --short HEAD)"
