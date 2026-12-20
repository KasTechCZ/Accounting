#!/usr/bin/env bash
# Builds a flat release for hosting where the FTP root is also the web root:
#
#   index.php, .htaccess, favicon.ico, robots.txt, assets/   (from www/)
#   app/ config/ database/ vendor/ temp/ log/ storage/       (denied via .htaccess)
#
# Usage: build-release.sh [build-dir]   (default: build)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
BUILD="${1:-$ROOT/build}"

rm -rf "$BUILD"
mkdir -p "$BUILD"

# Public files (www/ content goes to the web root)
cp -R "$ROOT/www/." "$BUILD/"
sed -i.bak "s#__DIR__ . '/../vendor/autoload.php'#__DIR__ . '/vendor/autoload.php'#" "$BUILD/index.php"
rm "$BUILD/index.php.bak"
grep -q "__DIR__ . '/vendor/autoload.php'" "$BUILD/index.php" || { echo "index.php autoload path not rewritten" >&2; exit 1; }

# Application files
cp -R "$ROOT/app" "$ROOT/config" "$BUILD/"
mkdir -p "$BUILD/database"
cp -R "$ROOT/database/migrations" "$BUILD/database/"
rm -f "$BUILD/config/local.neon" "$BUILD/config/local.neon.dist"

# Production dependencies (composer.json/lock are not deployed)
cp "$ROOT/composer.json" "$ROOT/composer.lock" "$BUILD/"
composer install --working-dir="$BUILD" --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
rm "$BUILD/composer.json" "$BUILD/composer.lock"

# Writable dirs, created next to index.php
mkdir -p "$BUILD/temp" "$BUILD/log" "$BUILD/storage"

# Deny web access to everything that is not public
for dir in app config database vendor temp log storage; do
	echo 'Require all denied' > "$BUILD/$dir/.htaccess"
done

echo "Release built in $BUILD"
