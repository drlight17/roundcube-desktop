<?php

/**
 * Apply the Roundcube Desktop tray-click patch to NativePHP's Electron source.
 *
 * NativePHP's menu-bar mode attaches a context menu on every platform, which
 * suppresses the tray click event on Linux. The patch keeps macOS menu-bar
 * behavior while letting Linux/Windows left-clicks toggle the main window.
 */
$base = __DIR__ . '/..';
$sources = [
    'menuBar.ts' => $base . '/patches/nativephp-electron/menuBar.ts',
    'menuBar.js' => $base . '/patches/nativephp-electron/menuBar.js',
    'window.ts' => $base . '/patches/nativephp-electron/window.ts',
    'window.js' => $base . '/patches/nativephp-electron/window.js',
    'app.ts' => $base . '/patches/nativephp-electron/app.ts',
    'app.js' => $base . '/patches/nativephp-electron/app.js',
];
$targets = [
    'menuBar.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/menuBar.ts',
    'menuBar.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/menuBar.js',
    'window.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/window.ts',
    'window.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/window.js',
    'app.ts' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/src/server/api/app.ts',
    'app.js' => $base . '/vendor/nativephp/desktop/resources/electron/electron-plugin/dist/server/api/app.js',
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
