#!/usr/bin/env bash
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$SCRIPT_DIR/.."

# Electron-based IDEs may export this, which forces Electron into Node mode.
unset ELECTRON_RUN_AS_NODE

# PHP installed by php.new is not on PATH in every shell (e.g. fish on Linux).
. "$SCRIPT_DIR/lib/php-path.sh"
ensure_php_path || { printf '\033[1;31merror:\033[0m PHP 8.3+ was not found. Run ./scripts/prepare.sh first.\n' >&2; exit 1; }

target="${1:-build}"
shift || true

exec php artisan desktop:build "$target" "$@"
