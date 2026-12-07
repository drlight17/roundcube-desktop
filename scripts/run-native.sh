#!/usr/bin/env bash
set -euo pipefail

# Electron-based IDEs may export this, which forces Electron into Node mode.
unset ELECTRON_RUN_AS_NODE

exec php artisan native:run "$@"
