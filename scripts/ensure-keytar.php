<?php

/**
 * Ensure the NativePHP Electron project has keytar available. NativePHP owns
 * that package.json, so composer/native installs can reset it.
 */
$electron = __DIR__ . '/../vendor/nativephp/desktop/resources/electron';
$packageJson = $electron . '/package.json';
$keytarModule = $electron . '/node_modules/keytar/package.json';

if (!is_file($packageJson)) {
    exit(0);
}

$package = json_decode((string) file_get_contents($packageJson), true);
$hasDependency = is_array($package) && isset($package['dependencies']['keytar']);

if ($hasDependency && is_file($keytarModule)) {
    exit(0);
}

$command = 'cd ' . escapeshellarg($electron) . ' && npm install keytar@^7.9.0 --save --no-audit --no-fund 2>&1';
exec($command, $output, $code);

if ($code !== 0) {
    fwrite(STDERR, "Unable to install keytar:\n" . implode("\n", $output) . "\n");
    exit(1);
}

echo "Installed keytar for the NativePHP Electron runtime.\n";
