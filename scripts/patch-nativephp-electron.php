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
];
$targets = [
    'menuBar.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/menuBar.ts',
    'menuBar.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/menuBar.js',
    'window.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/window.ts',
    'window.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/window.js',
    'app.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/app.ts',
    'app.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/app.js',
    'electron-builder.mjs' => $base . '/vendor/nativephp/desktop/resources/electron/electron-builder.mjs',
    'php.js' => $base . '/vendor/nativephp/desktop/resources/electron/php.js',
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

signDevelopmentElectron($base);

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
