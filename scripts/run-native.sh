#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$SCRIPT_DIR/.."

# Electron-based IDEs may export this, which forces Electron into Node mode.
unset ELECTRON_RUN_AS_NODE

info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
fail() { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }

# PHP installed by php.new is not on PATH in every shell (e.g. fish on Linux).
. "$SCRIPT_DIR/lib/php-path.sh"
ensure_php_path || fail "PHP 8.3+ was not found. Run ./scripts/prepare.sh first."

ELECTRON_DIR="vendor/nativephp/desktop/resources/electron"

if [ ! -d "$ELECTRON_DIR" ]; then
    fail "NativePHP Electron sources are missing. Run ./scripts/prepare.sh first."
fi

# The dev script runs electron-vite and php.js; both need the electron deps.
if [ ! -x "$ELECTRON_DIR/node_modules/.bin/electron-vite" ] || [ ! -d "$ELECTRON_DIR/node_modules/cross-env" ]; then
    info "Installing Electron dependencies (first run)"
    (cd "$ELECTRON_DIR" && npm install --no-audit --no-fund)
fi

# npm may skip lifecycle scripts (newer npm policy), leaving Electron without
# its binary; electron-vite then fails with "Electron uninstall".
if [ ! -f "$ELECTRON_DIR/node_modules/electron/path.txt" ]; then
    info "Downloading the Electron binary"
    (cd "$ELECTRON_DIR" && node node_modules/electron/install.js) \
        || fail "Downloading the Electron binary failed."
fi

# php.js unzips the bundled PHP binary; without it 'npm run dev' exits immediately.
if ! ls vendor/nativephp/php-bin/bin/*/*/php-*.zip >/dev/null 2>&1; then
    info "Downloading the NativePHP PHP binary"
    php artisan native:install --force --no-interaction || fail "native:install failed."

    ls vendor/nativephp/php-bin/bin/*/*/php-*.zip >/dev/null 2>&1 \
        || fail "The NativePHP PHP binary is still missing; check the native:install output."
fi

php scripts/ensure-keytar.php
php scripts/patch-nativephp-electron.php
php scripts/patch-nativephp-php-binary.php

exec php artisan native:run "$@"
