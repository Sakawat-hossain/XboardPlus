#!/usr/bin/env bash
set -euo pipefail

php -r 'if (version_compare(PHP_VERSION, "8.2.35", "<")) {
    fwrite(STDERR, "ERROR: PHP >= 8.2.35 is required; found " . PHP_VERSION . "\n");
    exit(1);
}'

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

mkdir -p .docker/.data storage/logs storage/theme plugins
$COMPOSER_BIN install --no-interaction --prefer-dist --no-dev --optimize-autoloader
php artisan storage:link || true
php artisan xboardplus:install

if id -u www >/dev/null 2>&1 && { [ -f "/etc/init.d/bt" ] || [ -f "/.dockerenv" ]; }; then
    chown -R www:www "$(pwd)"
fi
