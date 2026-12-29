#!/usr/bin/env bash
set -euo pipefail
die() { echo "$*" >&2; exit 1; }
root=/var/www/sevia_com_ua_usr/data/www/sevia.com.ua
cd -- "$(dirname -- "$0")"
[[ "$(pwd -P)" == "$root" && "$(id -un)" == sevia_com_ua_usr ]] || die "Wrong directory or site owner"
mode=${1:-auto}
[[ $# -le 1 && ( "$mode" == auto || "$mode" == code || "$mode" == deploy ) ]] || die "Usage: ./deploy-sevia.sh [auto|code|deploy]"
front=packages/frontend-sevia
sync_repo() {
    local dir=$1 url=$2 branch=$3
    [[ ! -L "$dir" ]] || die "Unexpected symlink: $dir"
    if [[ ! -d "$dir/.git" ]]; then
        git init -q "$dir"
        git -C "$dir" remote add origin "$url"
    fi
    [[ "$(git -C "$dir" remote get-url origin)" == "$url" ]] || die "Check origin in $dir"
    git -C "$dir" fetch origin "$branch"
    if git -C "$dir" rev-parse --verify HEAD >/dev/null 2>&1; then
        [[ "$(git -C "$dir" branch --show-current)" == "$branch" ]] || die "Wrong branch in $dir"
        git -C "$dir" diff --quiet HEAD -- || die "Local changes in $dir"
        git -C "$dir" merge --ff-only FETCH_HEAD
    else
        git -C "$dir" checkout --no-overwrite-ignore -b "$branch" FETCH_HEAD
    fi
}
sync_repo . https://github.com/basil832025/admin-core.git main
[[ ! -L packages ]] || die "Unexpected packages symlink"
sync_repo "$front" https://github.com/basil832025/frontend-sevia.git master
[[ -s "$front/public/build/frontend-sevia/manifest.json" ]] || die "Missing frontend build"
if [[ "$mode" == code || ( "$mode" == auto && ! -s .env ) ]]; then
    echo "Code only: assets and caches NOT updated. After configuring .env and storage, run bash deploy-sevia.sh deploy."
    exit 0
fi
[[ -s .env && ! -L .env ]] || die "Create a separate production .env"
[[ ! -L storage && ! -L bootstrap/cache && ! -L public ]] || die "Check production directories"
[[ -w storage/app/public && -d storage/app/public ]] || die "Check uploads directory"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts
php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->useEnvironmentPath(getcwd());
Dotenv\Dotenv::createImmutable(getcwd())->load();
$env = fn($key) => $_ENV[$key] ?? '';
if ($env('APP_PROJECT') !== 'duxi' || $env('APP_ENV') !== 'production'
    || $env('APP_DEBUG') !== 'false' || rtrim($env('APP_URL'), '/') !== 'https://sevia.com.ua'
    || !$env('APP_KEY') || $env('DB_CONNECTION') !== 'mysql' || !$env('DB_DATABASE') || $env('DB_URL')
    || $env('SESSION_COOKIE') !== 'sevia_prod_session' || $env('CACHE_PREFIX') !== 'sevia_prod_') {
    echo "Check production .env before continuing.\n";
    exit(1);
}
PHP
if [[ -e public/storage || -L public/storage ]]; then
    [[ -L public/storage && public/storage -ef storage/app/public ]] || die "Check public/storage link"
else
    ln -s ../storage/app/public public/storage
fi
echo "Clearing Laravel caches (preserving shared application data)..."
php artisan optimize:clear --except=cache
composer dump-autoload --no-dev --optimize --no-interaction
echo "Clearing Filament components and cached permissions..."
php artisan filament:clear-cached-components
php artisan permission:cache-reset
mkdir -p public/build/frontend-sevia public/vendor/frontend-sevia
cp -a "$front/public/build/frontend-sevia/." public/build/frontend-sevia/
cp -a "$front/public/." public/vendor/frontend-sevia/
echo "Rebuilding configuration and Blade views..."
php artisan config:cache
php artisan view:cache
echo "Checking effective configuration and Telegram page registration..."
php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->configurationIsCached() || config('project.name') !== 'duxi' || ! is_bool(config('telegram.enabled'))) {
    exitWithError('Check cached APP_PROJECT and TELEGRAM_ENABLED (true or false).');
}
if (config('telegram.enabled')) {
    $route = app('router')->getRoutes()->getByName('filament.admin.pages.telegram-settings');
    if (! $route || ! view()->exists('filament.pages.telegram-settings')) {
        exitWithError('Telegram route or view missing. Check admin-core and Filament registration.');
    }
    echo "Telegram: enabled, /{$route->uri()} registered. Menu requires General Settings access.\n";
} else {
    echo "Telegram: disabled by TELEGRAM_ENABLED.\n";
}

function exitWithError(string $message): never
{
    file_put_contents('php://stderr', $message.PHP_EOL);
    exit(1);
}
PHP
echo "Deployment completed"
