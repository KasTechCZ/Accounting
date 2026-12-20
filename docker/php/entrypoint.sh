#!/bin/sh
set -e

# First run convenience: install dependencies and create local config
if [ ! -f vendor/autoload.php ]; then
	composer install --no-interaction --prefer-dist
fi
if [ ! -f config/local.neon ]; then
	cp config/local.neon.dist config/local.neon
fi
mkdir -p temp log
chown -R www-data:www-data temp log 2>/dev/null || true

exec docker-php-entrypoint "$@"
