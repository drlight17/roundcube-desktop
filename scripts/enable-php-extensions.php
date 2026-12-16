<?php

/**
 * Enable PHP extensions required by the app (Windows installs often ship them
 * commented out). Exits non-zero when the ini cannot be updated or read.
 */

$required = ['fileinfo', 'zip', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'xml', 'tokenizer', 'ctype', 'ldap', 'gd'];
$loaded = array_map('strtolower', get_loaded_extensions());
$missing = array_values(array_filter($required, fn ($ext) => !in_array(strtolower($ext), $loaded, true)));

if ($missing === []) {
    exit(0);
}

if (PHP_OS_FAMILY === 'Windows') {
    $ini = php_ini_loaded_file() ?: (dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php.ini');
} else {
    $ini = php_ini_loaded_file() ?: '';
}

if ($ini === '' || !is_file($ini) || !is_writable($ini)) {
    fwrite(STDERR, 'Cannot edit php.ini. Enable these extensions manually: ' . implode(', ', $missing) . PHP_EOL);
    exit(1);
}

@copy($ini, $ini . '.desktop-backup');
$content = (string) file_get_contents($ini);

if (PHP_OS_FAMILY === 'Windows' && !preg_match('/^\s*extension_dir\s*=\s*"?[^"\r\n]+"?/mi', $content)) {
    $extDir = dirname($ini) . DIRECTORY_SEPARATOR . 'ext';

    if (is_dir($extDir)) {
        $content .= PHP_EOL . 'extension_dir = "' . $extDir . '"' . PHP_EOL;
    }
}

foreach ($missing as $ext) {
    $pattern = '/^\s*;\s*extension\s*=\s*"?((php_)?' . preg_quote($ext, '/') . '(\.dll)?)"?\s*$/mi';

    if (preg_match($pattern, $content)) {
        $content = (string) preg_replace($pattern, 'extension=' . $ext, $content);
        continue;
    }

    // Try the Windows dll name variant.
    $dllPattern = '/^\s*;\s*extension\s*=\s*"?php_' . preg_quote($ext, '/') . '\.dll"?\s*$/mi';

    if (preg_match($dllPattern, $content)) {
        $content = (string) preg_replace($dllPattern, 'extension=' . $ext, $content);
        continue;
    }

    $content .= PHP_EOL . 'extension=' . $ext . PHP_EOL;
}

file_put_contents($ini, $content);

fwrite(STDERR, 'Enabled PHP extensions in ' . $ini . ': ' . implode(', ', $missing) . PHP_EOL);
exit(0);
