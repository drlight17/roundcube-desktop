<?php

/**
 * Apply the Roundcube Desktop patches to NativePHP's Electron source.
 *
 * The patches keep the tray click behavior on macOS, Linux and Windows, add
 * the platform quit shortcuts, and make macOS notification and package
 * signing work.
 */
$base = __DIR__ . '/..';
$sources = [
    'menuBar.ts' => $base . '/patches/nativephp-electron/menuBar.ts',
    'menuBar.js' => $base . '/patches/nativephp-electron/menuBar.js',
    'window.ts' => $base . '/patches/nativephp-electron/window.ts',
    'window.js' => $base . '/patches/nativephp-electron/window.js',
    'app.ts' => $base . '/patches/nativephp-electron/app.ts',
    'app.js' => $base . '/patches/nativephp-electron/app.js',
    'electron-builder.mjs' => $base . '/patches/nativephp-electron/electron-builder.mjs',
    'php.js' => $base . '/patches/nativephp-electron/php.js',
    'alert.ts' => $base . '/patches/nativephp-electron/alert.ts',
    'alert.js' => $base . '/patches/nativephp-electron/alert.js',
    'main-index.js' => $base . '/patches/nativephp-electron/main-index.js',
];
$targets = [
    'menuBar.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/menuBar.ts',
    'menuBar.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/menuBar.js',
    'window.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/window.ts',
    'window.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/window.js',
    'main-index.js' => $base . '/vendor/nativephp/desktop/resources/electron/src/main/index.js',
    'app.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/app.ts',
    'app.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/app.js',
    'electron-builder.mjs' => $base . '/vendor/nativephp/desktop/resources/electron/electron-builder.mjs',
    'php.js' => $base . '/vendor/nativephp/desktop/resources/electron/php.js',
    'alert.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/alert.ts',
    'alert.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/alert.js',
];

foreach ($sources as $name => $source) {
    if (!is_file($source)) {
        fwrite(STDERR, "Tray patch file not found at {$source}\n");
        exit(1);
    }

    if (!is_file($targets[$name])) {
        // NativePHP is not installed yet; nothing to patch.
        continue;
    }

    if (md5_file($source) === md5_file($targets[$name])) {
        continue;
    }

    if (!copy($source, $targets[$name])) {
        fwrite(STDERR, "Unable to apply the tray patch to {$targets[$name]}\n");
        exit(1);
    }

    echo "Patched {$name}.\n";
}

patchNativeShortcutHandler($base);
patchNativePhpRuntime($base);
patchChildProcessQuitting($base);
patchNativeQueueWorker($base);

signDevelopmentElectron($base);

/**
 * Ensure production source builds use writable user-data cache paths, and run
 * pending migrations on every launch so old config directories are upgraded
 * even when the application version did not change.
 */
function patchNativeQueueWorker(string $base): void
{
    $file = $base . '/vendor/nativephp/desktop/src/QueueWorker.php';

    if (!is_file($file)) {
        return;
    }

    $contents = (string) file_get_contents($file);

    if (str_contains($contents, "'max_execution_time'")) {
        return;
    }

    $updated = str_replace(
        "                'memory_limit' => \"{\$config->memoryLimit}M\",
",
        "                'memory_limit' => \"{\$config->memoryLimit}M\",
                'max_execution_time' => '0',
",
        $contents,
        $count,
    );

    if ($count > 0) {
        file_put_contents($file, $updated);
        echo "Patched QueueWorker.php for unlimited queue execution time.\n";
    }
}

function patchChildProcessQuitting(string $base): void
{
    $files = [
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/childProcess.ts',
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/childProcess.js',
    ];

    foreach ($files as $file) {
        if (!is_file($file)) {
            continue;
        }

        $contents = (string) file_get_contents($file);

        if (str_contains($contents, 'Application is quitting')) {
            continue;
        }

        $updated = str_replace(
            "    if (getProcess(alias) !== undefined) {
        return state.processes[alias];
    }
",
            "    if (state.quitting) {
        return { pid: null, proc: null, settings, error: 'Application is quitting' };
    }

    if (getProcess(alias) !== undefined) {
        return state.processes[alias];
    }
",
            $contents,
            $count,
        );

        if ($count > 0) {
            file_put_contents($file, $updated);
            echo 'Patched ' . basename($file) . " for shutdown process guard.\n";
        }
    }
}

function patchNativePhpRuntime(string $base): void
{
    $files = [
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/php.ts',
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/php.js',
    ];

    foreach ($files as $file) {
        if (!is_file($file)) {
            continue;
        }

        $contents = (string) file_get_contents($file);
        $updated = str_replace(
            "return store.get('migrated_version') !== app.getVersion() && process.env.NODE_ENV !== 'development';",
            "return process.env.NODE_ENV !== 'development';",
            $contents,
        );
        $updated = str_replace(
            "if (runningSecureBuild()) {
        variables.APP_SERVICES_CACHE",
            "if (process.env.NODE_ENV !== 'development') {
        variables.APP_SERVICES_CACHE",
            $updated,
        );

        if (!str_contains($updated, 'PHP_CLI_SERVER_WORKERS')) {
            $updated = str_replace(
                "NATIVEPHP_RUNNING: 'true',",
                "NATIVEPHP_RUNNING: 'true',\n        PHP_CLI_SERVER_WORKERS: process.env.PHP_CLI_SERVER_WORKERS || '4',",
                $updated,
            );
        }

        $isTypescript = str_ends_with($file, '.ts');

        $updated = str_replace(
            "import { join } from 'path';",
            "import { dirname, join } from 'path';",
            $updated,
        );

        if ($isTypescript) {
            $updated = str_replace(
                "function getDefaultPhpIniSettings() {
    return {
        memory_limit: '512M',
        'curl.cainfo': state.caCert,
        'openssl.cafile': state.caCert,
    };
}",
                "function getDefaultPhpIniSettings() {
    const settings: Record<string, string> = {
        memory_limit: '512M',
        'curl.cainfo': state.caCert,
        'openssl.cafile': state.caCert,
    };
    const extensionDir = join(dirname(state.php), 'ext');

    if (existsSync(extensionDir)) {
        settings.extension_dir = extensionDir;
    }

    return settings;
}",
                $updated,
            );
        } else {
            $updated = str_replace(
                "function getDefaultPhpIniSettings() {
    return {
        memory_limit: '512M',
        'curl.cainfo': state.caCert,
        'openssl.cafile': state.caCert,
    };
}",
                "function getDefaultPhpIniSettings() {
    const settings = {
        memory_limit: '512M',
        'curl.cainfo': state.caCert,
        'openssl.cafile': state.caCert,
    };
    const extensionDir = join(dirname(state.php), 'ext');
    if (existsSync(extensionDir)) {
        settings.extension_dir = extensionDir;
    }
    return settings;
}",
                $updated,
            );
        }

        if ($updated !== $contents) {
            file_put_contents($file, $updated);
            echo 'Patched ' . basename($file) . " (runtime env/migrations).\n";
        }
    }
}

/**
 * NativePHP's electron-toolkit optimizer handles F12 in development, which
 * conflicts with our own F12/devtools toggle (it toggles twice). Disable that
 * handler; app.ts handles F12 in both development and packaged builds.
 */
function patchNativeShortcutHandler(string $base): void
{
    $files = [
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/index.ts',
        $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/index.js',
    ];

    foreach ($files as $file) {
        if (!is_file($file)) {
            continue;
        }

        $contents = (string) file_get_contents($file);

        if (!str_contains($contents, 'optimizer.watchWindowShortcuts(window);')) {
            continue;
        }

        $updated = str_replace(
            'optimizer.watchWindowShortcuts(window);',
            '/* F12/devtools is handled by the Roundcube Desktop app patch. */',
            $contents,
        );

        if ($updated !== $contents) {
            file_put_contents($file, $updated);
            echo 'Patched ' . basename(dirname($file)) . '/index.' . (str_ends_with($file, '.ts') ? 'ts' : 'js') . " (shortcut handler).\n";
        }
    }
}

/**
 * macOS 26 only delivers notifications when the app's code signing identifier
 * matches its bundle identifier. The downloadable Electron.app is only
 * linker-signed as "Electron", so ad-hoc sign the development copy using its
 * own bundle identifier. Packaged builds are signed by electron-builder.
 */
function signDevelopmentElectron(string $base): void
{
    if (PHP_OS_FAMILY !== 'Darwin') {
        return;
    }

    $app = $base . '/vendor/nativephp/desktop/resources/electron/node_modules/electron/dist/Electron.app';

    if (!is_dir($app)) {
        return;
    }

    $bundleId = trim((string) @shell_exec(
        'plutil -extract CFBundleIdentifier raw ' . escapeshellarg($app . '/Contents/Info.plist') . ' 2>/dev/null'
    ));

    if ($bundleId === '') {
        $bundleId = 'com.github.Electron';
    }

    exec('codesign -dv --verbose=4 ' . escapeshellarg($app) . ' 2>&1', $details, $status);
    $details = implode("\n", $details);

    if ($status === 0
        && preg_match('/^Identifier=' . preg_quote($bundleId, '/') . '$/m', $details)
        && preg_match('/Sealed Resources version=\d+/', $details)) {
        return;
    }

    // Re-signing a running bundle can corrupt it; the next launch will fix it.
    exec('pgrep -f ' . escapeshellarg($app . '/Contents/MacOS/Electron') . ' 2>/dev/null', $pids, $running);

    if ($running === 0) {
        fwrite(STDERR, "Skipping Electron signing because the app is running.\n");

        return;
    }

    exec(
        'codesign --force --deep --sign - --identifier ' . escapeshellarg($bundleId) . ' ' . escapeshellarg($app) . ' 2>&1',
        $output,
        $status,
    );

    if ($status !== 0) {
        fwrite(STDERR, 'Unable to ad-hoc sign the development Electron app: ' . implode("\n", $output) . "\n");

        return;
    }

    echo "Signed the development Electron app for macOS notifications.\n";
}
