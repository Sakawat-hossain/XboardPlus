#!/usr/bin/env bash
set -euo pipefail

php -r 'if (version_compare(PHP_VERSION, "8.2.35", "<")) {
    fwrite(STDERR, "ERROR: PHP >= 8.2.35 is required; found " . PHP_VERSION . "\n");
    exit(1);
}'

if [ -f .env ]; then
    chmod 600 .env 2>/dev/null || true
fi

php artisan xboardplus:verify-deployment "$@"
