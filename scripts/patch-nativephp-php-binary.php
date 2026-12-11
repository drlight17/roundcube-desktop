<?php

/**
 * NativePHP pins the Electron runtime PHP to PHP_MAJOR.MINOR of the installed
 * CLI PHP. When that build is not present in vendor/nativephp/php-bin (for
 * example PHP 8.6 while only 8.3-8.5 are bundled) the dev unzip step exits 1.
 *
 * This rewrites the version expression to the newest bundled binary available.
 */

$base = dirname(__DIR__);
$binRoot = $base . '/vendor/nativephp/php-bin/bin';

$os = match (PHP_OS_FAMILY) {
    'Windows' => 'win',
    'Darwin' => 'mac',
    default => 'linux',
};
$arch = str_contains(strtolower(php_uname('m')), 'arm') || str_contains(strtolower(php_uname('m')), 'aarch64') ? 'arm64' : 'x64';

$zips = glob($binRoot . '/' . $os . '/' . $arch . '/php-*.zip') ?: [];
$versions = array_map(fn ($file) => preg_replace('/^php-|\.zip$/', '', basename($file)), $zips);
usort($versions, 'version_compare');

$installed = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$chosen = in_array($installed, $versions, true) ? $installed : end($versions);

if ($chosen === false || $chosen === '') {
    fwrite(STDERR, "No bundled PHP binary found under {$binRoot}/{$os}/{$arch}.\n");
    exit(1);
}

$targets = [
    $base . '/vendor/nativephp/desktop/src/Drivers/Electron/Traits/ExecuteCommand.php',
    $base . '/vendor/nativephp/desktop/src/Drivers/Electron/Commands/BuildCommand.php',
];

foreach ($targets as $file) {
    if (!is_file($file)) {
        continue;
    }

    $contents = (string) file_get_contents($file);
    $updated = preg_replace(
        "/PHP_MAJOR_VERSION\.'\\.'\.PHP_MINOR_VERSION/",
        "'" . $chosen . "'",
        $contents,
        -1,
        $count,
    );

    if ($count > 0) {
        file_put_contents($file, $updated);
        echo 'Pinned NativePHP PHP binary to ' . $chosen . ' in ' . basename($file) . PHP_EOL;
    }
}
