#!/usr/bin/env bash
# Prepare a fresh clone for development on Linux, macOS and Windows (Git Bash).
# Usage: ./scripts/prepare.sh
# Optional: PREPARE_SKIP_NATIVE=1 ./scripts/prepare.sh   (skip Electron download)
set -euo pipefail

cd "$(dirname "$0")/.."

# Remember the caller's PATH so we can tell them about PHP locations we add.
ORIGINAL_PATH="$PATH"

. scripts/lib/php-path.sh

info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m warn:\033[0m %s\n' "$*"; }
fail() { printf '\033[1;31merror:\033[0m %s\n' "$*" >&2; exit 1; }
have() { command -v "$1" >/dev/null 2>&1; }

# A previous run may have installed PHP outside this shell's PATH.
ensure_php_path || true

case "$(uname -s)" in
    Darwin) OS=mac ;;
    Linux) OS=linux ;;
    MINGW*|MSYS*|CYGWIN*) OS=windows ;;
    *) OS=unknown ;;
esac

info "Detected OS: $OS"

# --- Windows prerequisites via Chocolatey -----------------------------------
choco_cmd() {
    if have choco.exe; then command -v choco.exe; elif have choco; then command -v choco; fi
}

if [ "$OS" = "windows" ]; then
    if [ -z "$(choco_cmd)" ] && have powershell.exe; then
        info "Chocolatey not found; installing it first (may show a UAC prompt)"
        powershell.exe -NoProfile -Command "Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://community.chocolatey.org/install.ps1'))" || true
    fi

    # Chocolatey shims live here; make them visible in this Git Bash session.
    export PATH="/c/ProgramData/chocolatey/bin:/c/Program Files/nodejs:/c/ProgramData/ComposerSetup/bin:$PATH"
    hash -r || true

    CH="$(choco_cmd)"

    if [ -n "$CH" ]; then
        info "Installing Windows dependencies with Chocolatey (PHP, Composer, Node.js, Git)"
        # Run from an elevated shell (Administrator) if Chocolatey needs it.
        "$CH" install -y --no-progress php composer nodejs-lts git || \
            warn "Chocolatey install reported an error; continuing with the checks below."
        hash -r || true
    else
        warn "Chocolatey is unavailable; falling back to php.new and winget where possible."
    fi
fi

# --- PHP 8.3+ ---------------------------------------------------------------
php_ok() {
    have php && php -r 'exit(version_compare(PHP_VERSION, "8.3.0", ">=") ? 0 : 1);' >/dev/null 2>&1
}

if ! php_ok; then
    warn "PHP 8.3+ not found. Trying the official Laravel installer (php.new)."
    if [ "$OS" = "windows" ]; then
        if have powershell.exe; then
            powershell.exe -NoProfile -Command "Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))"
            fail "PHP was installed. Reopen Git Bash (so PATH refreshes) and run ./scripts/prepare.sh again."
        fi
        fail "Install PHP 8.3+ from https://php.new/install/windows/8.5, reopen the terminal, then rerun this script."
    fi

    if have curl; then
        # Installs PHP and Composer into the user's environment.
        curl -fsSL "https://php.new/install/$OS/8.5" | bash || true
        ensure_php_path || true
    fi

    php_ok || fail "PHP 8.3+ is still unavailable. Install it from https://php.new and rerun this script."
fi

info "PHP $(php -r 'echo PHP_VERSION;')"

# --- PHP extensions ---------------------------------------------------------
required_exts_ok() {
    php -r 'exit(count(array_diff(["fileinfo","zip","mbstring","openssl","pdo_sqlite","sqlite3","xml","tokenizer","ctype"], array_map("strtolower", get_loaded_extensions()))) === 0 ? 0 : 1);' >/dev/null 2>&1
}

if [ "$OS" = "windows" ]; then
    # Also enables php_ldap for the LDAP address book on Windows.
    php scripts/enable-php-extensions.php || true
fi

if ! required_exts_ok; then
    warn "Some required PHP extensions are disabled; trying to enable them."
    php scripts/enable-php-extensions.php || true

    if ! required_exts_ok; then
        php -r '
            $need = ["fileinfo","zip","mbstring","openssl","pdo_sqlite","sqlite3","xml","tokenizer","ctype"];
            $missing = array_values(array_diff($need, array_map("strtolower", get_loaded_extensions())));
            fwrite(STDERR, "Missing PHP extensions: " . implode(", ", $missing) . PHP_EOL);
            fwrite(STDERR, "ini: " . (php_ini_loaded_file() ?: "none") . PHP_EOL);
        '
        fail "Enable the PHP extensions above (php.ini) and rerun this script."
    fi
fi

# --- LDAP + GD extensions (Roundcube runs on a system PHP when available) ----
ldap_ext_ok() {
    php -r 'exit(extension_loaded("ldap") ? 0 : 1);' >/dev/null 2>&1
}

gd_ext_ok() {
    php -r 'exit(extension_loaded("gd") ? 0 : 1);' >/dev/null 2>&1
}

if ! ldap_ext_ok || ! gd_ext_ok; then
    info "Enabling PHP LDAP/GD extensions (LDAP address book, avatars)"

    if [ "$OS" = "windows" ]; then
        php scripts/enable-php-extensions.php || true
    elif [ "$OS" = "linux" ]; then
        PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
        SUDO=""

        if [ "$(id -u)" != "0" ]; then
            if have sudo && sudo -n true >/dev/null 2>&1; then
                SUDO="sudo -n"
            fi
        fi

        if [ -n "$SUDO" ] || [ "$(id -u)" = "0" ]; then
            # Roundcube needs a system PHP with the full extension set (not only
            # ldap/gd), because the bundled NativePHP PHP cannot load ldap.
            if have apt-get; then
                $SUDO apt-get update -y >/dev/null 2>&1 || true
                $SUDO apt-get install -y php-cli php-ldap php-gd php-mbstring php-xml php-zip php-intl php-sqlite3 php-curl || true
            elif have dnf; then
                $SUDO dnf install -y php-cli php-ldap php-gd php-mbstring php-xml php-zip php-intl php-pdo php-curl || true
            elif have yum; then
                $SUDO yum install -y php-cli php-ldap php-gd php-mbstring php-xml php-zip php-intl php-pdo php-curl || true
            elif have apk; then
                $SUDO apk add --no-cache "php${PHP_VER//./}-cli" "php${PHP_VER//./}-ldap" "php${PHP_VER//./}-gd" "php${PHP_VER//./}-mbstring" "php${PHP_VER//./}-xml" "php${PHP_VER//./}-zip" "php${PHP_VER//./}-intl" "php${PHP_VER//./}-sqlite3" "php${PHP_VER//./}-session" "php${PHP_VER//./}-dom" "php${PHP_VER//./}-curl" || $SUDO apk add --no-cache php-ldap php-gd php-mbstring php-xml php-zip php-intl php-sqlite3 || true
            elif have pacman; then
                $SUDO pacman -S --noconfirm php php-gd || true
            fi
        else
            warn "Run one of these as root to install the LDAP/GD extensions, then rerun this script:"
            warn "  Debian/Ubuntu: apt-get install -y php${PHP_VER}-ldap php${PHP_VER}-gd (or php-ldap php-gd)"
            warn "  Fedora/RHEL:   dnf install -y php-ldap"
            warn "  Alpine:        apk add php${PHP_VER//./}-ldap"
            warn "  Arch:          pacman -S php-ldap"
        fi

        # Verify that some PHP binary has every extension Roundcube needs; show
        # which one the app will pick (PhpRuntime scans these candidates).
        found_rc_php=""
        for candidate in /usr/bin/php /usr/bin/php[0-9]* /usr/local/bin/php; do
            [ -x "$candidate" ] || continue
            if "$candidate" -r 'foreach (["ldap","gd","zip","mbstring","openssl","pdo_sqlite","fileinfo","intl","xml","dom","json","iconv","ctype","session"] as $e) { if (!extension_loaded($e)) { exit(1); } } exit(0);' >/dev/null 2>&1; then
                found_rc_php="$candidate"
                break
            fi
        done
        if [ -n "$found_rc_php" ]; then
            info "Roundcube will use system PHP: $found_rc_php"
        fi
    elif [ "$OS" = "mac" ]; then
        if have brew; then
            # Homebrew's PHP usually bundles ldap; if not, enable it when the
            # shared module is provided.
            php scripts/enable-php-extensions.php || true
        fi
    fi

    if ldap_ext_ok && gd_ext_ok; then
        info "PHP LDAP and GD extensions are enabled"
    elif ldap_ext_ok; then
        warn "PHP LDAP is enabled, but GD is missing (generated avatars need it)."
    else
        warn "PHP LDAP extension is still not loaded; the LDAP address book will stay disabled."
        case "$OS" in
            linux) warn "Install a system PHP with ldap, gd and the other Roundcube extensions (e.g. apt-get install php-cli php-ldap php-gd php-mbstring php-xml php-zip php-intl php-sqlite3) and rerun this script." ;;
            mac) warn "Use a PHP build with the ldap and gd extensions (e.g. Homebrew PHP) and rerun this script." ;;
        esac
    fi
fi

# --- Composer ---------------------------------------------------------------
if have composer; then
    COMPOSER=(composer)
else
    warn "Composer not found; installing a local composer.phar."
    mkdir -p .composer
    php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');" \
        && php /tmp/composer-setup.php --install-dir=.composer --filename=composer.phar --quiet \
        || fail "Could not download Composer. Install it from https://getcomposer.org then rerun."
    COMPOSER=(php .composer/composer.phar)
fi

# --- Node.js / npm ----------------------------------------------------------
node_ok() {
    have node && have npm && node -e 'process.exit(parseInt(process.versions.node, 10) >= 18 ? 0 : 1)' >/dev/null 2>&1
}

if ! node_ok; then
    warn "Node.js 18+ not found. Attempting to install it."
    if [ "$OS" = "mac" ] && have brew; then
        brew install node
    elif [ "$OS" = "linux" ] && have apt-get; then
        warn "Run: sudo apt-get install -y nodejs npm   (then rerun this script)"
    elif [ "$OS" = "windows" ]; then
        if [ -n "$(choco_cmd)" ]; then
            "$(choco_cmd)" install -y --no-progress nodejs-lts || true
            hash -r || true
        elif have winget.exe; then
            winget.exe install --id OpenJS.NodeJS.LTS -e --accept-source-agreements --accept-package-agreements
        fi
    fi
    node_ok || fail "Install Node.js 18+ from https://nodejs.org and rerun this script."
fi

info "Node $(node -v), npm $(npm -v)"

# --- Project dependencies ---------------------------------------------------
info "Installing PHP dependencies"
"${COMPOSER[@]}" install --no-interaction --prefer-dist

info "Installing JavaScript dependencies"
npm install --no-audit --no-fund

# --- Environment ------------------------------------------------------------
if [ ! -f .env ]; then
    info "Creating .env from .env.example"
    cp .env.example .env
fi

if ! grep -q '^APP_KEY=base64:' .env 2>/dev/null; then
    info "Generating application key"
    php artisan key:generate --force --ansi
fi

mkdir -p database
[ -f database/database.sqlite ] || touch database/database.sqlite

info "Running database migrations"
php artisan migrate --force --ansi || warn "Migrations reported an error; check the output above."

# --- Storage permissions ----------------------------------------------------
info "Preparing storage directories"
mkdir -p storage/app storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

# --- NativePHP / Electron ---------------------------------------------------
if [ "${PREPARE_SKIP_NATIVE:-0}" = "1" ]; then
    warn "PREPARE_SKIP_NATIVE=1: skipping NativePHP/Electron installation."
else
    info "Installing NativePHP Electron runtime (first run downloads Electron; be patient)"
    php artisan native:install --force --no-interaction || fail "native:install failed."

    info "Installing Electron dependencies"
    (cd vendor/nativephp/desktop/resources/electron && npm install --no-audit --no-fund) \
        || fail "Installing Electron dependencies failed."

    if [ ! -f vendor/nativephp/desktop/resources/electron/node_modules/electron/path.txt ]; then
        info "Downloading the Electron binary"
        (cd vendor/nativephp/desktop/resources/electron && node node_modules/electron/install.js) \
            || fail "Downloading the Electron binary failed."
    fi
fi

info "Applying Electron patches and keytar"
php scripts/patch-nativephp-electron.php
php scripts/ensure-keytar.php
php scripts/patch-nativephp-php-binary.php

# --- Assets -----------------------------------------------------------------
if grep -rqs '@vite' resources/views; then
    info "Building front-end assets"
    npm run build
fi

# --- Shell PATH hint --------------------------------------------------------
HERD_LITE_BIN="${HERD_LITE_BIN:-$HOME/.config/herd-lite/bin}"
if [ -x "$HERD_LITE_BIN/php" ]; then
    case ":$ORIGINAL_PATH:" in
        *":$HERD_LITE_BIN:"*) ;;
        *)
            warn "PHP is installed in $HERD_LITE_BIN, which is not on your shell's PATH."
            printf '    The dev scripts find it automatically, but to use php/composer directly:\n'
            printf '      fish:     fish_add_path %s\n' "$HERD_LITE_BIN"
            printf '      bash/zsh: echo '\''export PATH="%s:$PATH"'\'' >> ~/.profile\n' "$HERD_LITE_BIN"
            ;;
    esac
fi

info "Done."
printf '\nRun the app:            ./scripts/run-native.sh\n'
printf 'Build a distributable:  ./scripts/build.sh <target>   (e.g. build-linux, build-win, build-mac)\n\n'
