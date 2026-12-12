#!/usr/bin/env bash
# Shared PHP lookup for the dev scripts.
#
# php.new (Herd Lite) installs PHP into ~/.config/herd-lite/bin but only updates
# the profiles of shells it knows about. On Linux with fish (and other shells it
# does not configure) a fresh terminal has no `php`, so the scripts must find
# the interpreter themselves instead of assuming it is on PATH.

php_is_usable() {
    command -v php >/dev/null 2>&1 \
        && php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' >/dev/null 2>&1
}

# Prepends known PHP install locations until a usable PHP 8.3+ is found.
ensure_php_path() {
    php_is_usable && return 0

    for dir in \
        "${HERD_LITE_BIN:-$HOME/.config/herd-lite/bin}" \
        "$HOME/.local/bin" \
        "/usr/local/bin" \
        "/opt/homebrew/bin" \
        "/c/ProgramData/chocolatey/bin" \
        "/c/Program Files/nodejs" \
        "/c/ProgramData/ComposerSetup/bin"; do
        [ -x "$dir/php" ] || [ -x "$dir/php.exe" ] || continue
        case ":$PATH:" in
            *":$dir:"*) ;;
            *) PATH="$dir:$PATH"; export PATH ;;
        esac
    done

    hash -r 2>/dev/null || true
    php_is_usable
}
