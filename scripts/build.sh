#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

# Electron-based IDEs may export this, which forces Electron into Node mode.
unset ELECTRON_RUN_AS_NODE

target="${1:-build}"
shift || true

exec php artisan desktop:build "$target" "$@"
