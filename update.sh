#!/usr/bin/env bash
set -euo pipefail

if [ ! -d ".git" ]; then
    echo "Please deploy using Git." >&2
    exit 1
fi

if ! command -v git >/dev/null 2>&1; then
    echo "Git is not installed. Please install git and try again." >&2
    exit 1
fi

php -r 'if (version_compare(PHP_VERSION, "8.2.35", "<")) {
    fwrite(STDERR, "ERROR: PHP >= 8.2.35 is required; found " . PHP_VERSION . "\n");
    exit(1);
}'

repo_root="$(pwd)"
if ! git config --global --get-all safe.directory | grep -Fx "$repo_root" >/dev/null 2>&1; then
    git config --global --add safe.directory "$repo_root"
fi

git fetch origin main
git pull --ff-only origin main

if command -v composer >/dev/null 2>&1; then
    COMPOSER_BIN="composer"
else
    EXPECTED_SIG="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o composer-setup.php
    ACTUAL_SIG="$(php -r "echo hash_file('sha384', 'composer-setup.php');")"
    if [ "$EXPECTED_SIG" != "$ACTUAL_SIG" ]; then
        rm -f composer-setup.php
        echo "ERROR: Composer installer signature mismatch." >&2
        exit 1
    fi
    php composer-setup.php --quiet
    rm -f composer-setup.php
    COMPOSER_BIN="php composer.phar"
fi

$COMPOSER_BIN install --no-interaction --prefer-dist --no-dev --optimize-autoloader
php artisan xboardplus:update
php artisan config:clear
php artisan view:clear
php artisan config:cache
php artisan view:cache

if id -u www >/dev/null 2>&1 && { [ -f "/etc/init.d/bt" ] || [ -f "/.dockerenv" ]; }; then
    chown -R www:www "$(pwd)"
fi

php artisan xboardplus:verify-deployment || true
